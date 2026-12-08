<?php

namespace App\Services\Psv;

use App\Models\PsvRoute;
use Illuminate\Support\Facades\Http;

/**
 * Reads the Transport Authority's published route lists (route taxis / ZRs and minibuses) from ta.gov.bb and turns
 * each into two DRAFT routes — the way out and the way back — with the line drafted from the written description.
 *
 * The site gives a number, a name, a terminal and a description for each route; no fare, hours or stops. Nothing is
 * published by the import: every line is a draft for an admin to check on the map.
 */
class PsvTaImporter
{
    public const BASE = 'https://www.ta.gov.bb';

    /** List page → our operator. */
    public const LISTS = ['zr' => 'RouteTaxis', 'minibus' => 'Minibus'];

    private const END_MARKERS = '/^(see all routes|explore( the)? route.*|view( the)? route.*|back to routes?|all routes|terminal|operators?|description|route map|map)\s*:?$/iu';

    public function __construct(private PsvRouteDrafter $drafter) {}

    // ---------------------------------------------------------------- reading the site

    /** @return list<array{operator: string, code: string, name: ?string, url: string}> */
    public function index(string $operator): array
    {
        $section = self::LISTS[$operator];
        $html = $this->get(self::BASE."/Routes/{$section}/");

        return self::parseIndex($html, $operator);
    }

    /** @return array{number: ?string, name: ?string, terminal: ?string, description: ?string} */
    public function page(string $url): array
    {
        return self::parsePage($this->get($url));
    }

    private function get(string $url): string
    {
        $res = Http::withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; RouteImport/1.0)', 'Accept' => 'text/html'])
            ->timeout(25)->retry(2, 800, throw: false)->get($url);
        if (! $res->successful()) {
            throw new \RuntimeException("{$url} answered ".$res->status());
        }

        return $res->body();
    }

    /** Every link to a route page, once, in the order listed. */
    public static function parseIndex(string $html, string $operator): array
    {
        $section = self::LISTS[$operator];
        $routes = [];
        preg_match_all('#<a\b[^>]*href=["\']([^"\']*/Routes/'.$section.'/([0-9A-Za-z_-]{1,8})/?)["\'][^>]*>(.*?)</a>#isu', $html, $m, PREG_SET_ORDER);
        foreach ($m as [, $href, $code, $inner]) {
            $text = self::text($inner);
            $routes[$code] ??= ['operator' => $operator, 'code' => $code, 'name' => null,
                'url' => str_starts_with($href, 'http') ? $href : self::BASE.'/'.ltrim($href, '/')];
            // Each route is linked twice: by its number and by its name.
            if ($text !== '' && strcasecmp($text, $code) !== 0 && strcasecmp(ltrim($text, '0'), ltrim($code, '0')) !== 0 && $routes[$code]['name'] === null) {
                $routes[$code]['name'] = $text;
            }
        }

        return array_values($routes);
    }

    /** A route page: "Route 10 - Newton / Transport Authority" in the title; Terminal, Operators, Description in the body. */
    public static function parsePage(string $html): array
    {
        $number = $name = null;
        if (preg_match('#<title[^>]*>(.*?)</title>#isu', $html, $t)) {
            $title = preg_replace('#\s*[/|]\s*Transport Authority.*$#iu', '', self::text($t[1]));
            if (preg_match('/^Route\s+([0-9A-Za-z]{1,8})\s*[-–—:]\s*(.+)$/iu', $title, $m)) {
                [$number, $name] = [$m[1], trim($m[2])];
            }
        }
        $lines = self::lines($html);

        return ['number' => $number, 'name' => $name, 'terminal' => self::field($lines, 'Terminal', false), 'description' => self::field($lines, 'Description', true)];
    }

    /** The text under a label ("Description"), up to the next label or the end of the route's details. */
    private static function field(array $lines, string $label, bool $long): ?string
    {
        foreach ($lines as $i => $line) {
            if (! preg_match('/^'.$label.'\s*:?\s*(.*)$/iu', $line, $m)) {
                continue;
            }
            $parts = $m[1] !== '' ? [$m[1]] : [];
            // Only a label when it stands on its own, or is followed by a colon.
            if ($m[1] !== '' && ! preg_match('/^'.$label.'\s*:/iu', $line)) {
                continue;
            }
            for ($j = $i + 1; $j < count($lines) && count($parts) < ($long ? 60 : 1); $j++) {
                if (preg_match(self::END_MARKERS, $lines[$j])) {
                    break;
                }
                $parts[] = $lines[$j];
            }
            $value = preg_replace('/\s*(?:←\s*)?See All Routes\b.*$/isu', '', implode(' ', $parts)); // the link after the details, and the page footer
            $value = trim(preg_replace('/\s+/u', ' ', $value), " \t.,;:-");
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** The visible text of a page, one line per block. */
    private static function lines(string $html): array
    {
        $html = preg_replace('#<(script|style|noscript|svg|head)\b.*?</\1>#isu', ' ', $html) ?? $html;
        $html = preg_replace('#<[^>]+>#u', "\n", $html) ?? $html;
        $out = [];
        foreach (explode("\n", html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')) as $l) {
            $l = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $l));
            if ($l !== '') {
                $out[] = $l;
            }
        }

        return $out;
    }

    private static function text(string $html): string
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** For checking what the import sees on a page. */
    public function rawLines(string $url): array
    {
        return self::lines($this->get($url));
    }

    // ---------------------------------------------------------------- saving and drawing

    public static function ref(string $operator, string $code, string $way): string
    {
        return "ta:{$operator}:".strtolower($code).":{$way}";
    }

    /**
     * Creates the draft routes for one Transport Authority route (or finds them, when imported before): the way out
     * and the way back, or a single route when it is written as a loop. Routes that already exist are left exactly
     * as they are.
     *
     * @param  array{operator: string, code: string, number: ?string, name: ?string, terminal: ?string, description: ?string}  $r
     * @return array{out: PsvRoute, back: ?PsvRoute, created: int}
     */
    public function save(array $r, float $fare = 0, ?int $areaId = null): array
    {
        $created = 0;
        $made = ['out' => null, 'back' => null];
        $name = $r['name'] ?: 'Route '.$r['code'];
        foreach (self::directions((string) $r['description']) as $way => $direction) {
            $ref = self::ref($r['operator'], $r['code'], $way);
            $route = PsvRoute::query()->where('source_ref', $ref)->first();
            if (! $route) {
                $route = PsvRoute::query()->create([
                    'service_area_id' => $areaId, 'operator' => $r['operator'], 'number' => mb_substr($r['number'] ?: $r['code'], 0, 16),
                    'name' => mb_substr($name, 0, 160), 'direction' => mb_substr($direction, 0, 80), 'fare' => $fare, 'hail_anywhere' => true,
                    'status' => 'draft', 'source_description' => $r['description'], 'source_ref' => $ref,
                ]);
                $created++;
            }
            $made[$way] = $route;
        }

        return ['out' => $made['out'], 'back' => $made['back'], 'created' => $created];
    }

    /**
     * Which way each route travels, from the text: "Connell Town to Speightstown via …" is "To Speightstown" on the
     * way out and "To Connell Town" on the way back. A loop is one route.
     *
     * @return array{out: string, back?: string}
     */
    public static function directions(string $description): array
    {
        $parsed = PsvRouteDrafter::parse($description);
        if (PsvRouteDrafter::isLoop($parsed)) {
            return ['out' => 'Loop'];
        }
        [$from, $to] = PsvRouteDrafter::ends($description);
        $from ??= $parsed['outbound'][0] ?? null;
        $to ??= $parsed['outbound'] ? end($parsed['outbound']) : null;

        return ['out' => $to ? 'To '.$to : 'Outbound', 'back' => $from ? 'To '.$from : 'Return'];
    }

    /**
     * Drafts the line of each direction from the description. A route that is published, or already has a line, is
     * not touched unless $redraw (and a published one never is).
     *
     * @return array{drawn: int, skipped: int, problems: list<string>}
     */
    public function draw(PsvRoute $out, ?PsvRoute $back, bool $redraw = false): array
    {
        $result = ['drawn' => 0, 'skipped' => 0, 'problems' => []];
        $parsed = PsvRouteDrafter::parse((string) $out->source_description);
        $outPath = $out->path ?? [];

        foreach (array_filter(['outbound' => $out, 'return' => $back]) as $way => $route) {
            if ($route->isPublished() || (count($route->path ?? []) >= 2 && ! $redraw)) {
                $result['skipped']++;

                continue;
            }
            $names = $parsed[$way];
            $notes = [];
            $path = [];
            if (count($names) >= 2) {
                try {
                    $draft = $this->drafter->draft($names);
                    $path = $draft['path'];
                    if ($draft['error']) {
                        $notes[] = $draft['error'];
                    }
                    $missing = array_column(array_filter($draft['places'], fn ($p) => ! $p['found']), 'name');
                    if ($missing) {
                        $notes[] = 'Not found on the map: '.implode(', ', $missing).'.';
                    }
                } catch (\Throwable $e) {
                    $notes[] = 'Google Maps could not be reached ('.mb_substr($e->getMessage(), 0, 120).').';
                }
            } elseif ($way === 'outbound') {
                $notes[] = 'The description could not be read as a list of places.';
            }
            if ($way === 'return' && count($path) < 2 && count($outPath) >= 2) {
                $path = array_reverse($outPath);
                $notes[] = count($names) >= 2 ? 'The way back could not be drawn: this is the way out, reversed.' : 'No way back in the description: this is the way out, reversed.';
            }
            if (count($path) >= 2) {
                $route->path = $path;
                $result['drawn']++;
                if ($way === 'outbound') {
                    $outPath = $path;
                }
            } else {
                $notes[] = 'No line was drawn.';
            }
            $route->source_notes = $notes ? implode(' ', $notes) : null;
            $route->save();
            if ($notes) {
                $result['problems'][] = ($way === 'outbound' ? 'out: ' : 'back: ').implode(' ', $notes);
            }
        }

        return $result;
    }
}
