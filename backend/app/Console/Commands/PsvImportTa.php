<?php

namespace App\Console\Commands;

use App\Models\ServiceArea;
use App\Services\Psv\PsvRouteDrafter;
use App\Services\Psv\PsvTaImporter;
use Illuminate\Console\Command;

/**
 * Imports the Transport Authority's ZR and minibus routes from ta.gov.bb.
 *
 *   (no options)   read the site and list what was found. Nothing is saved.
 *   --save         create the routes as drafts (two per route: the way out and the way back).
 *   --draw         also draft each line from its description with Google Maps.
 *   --publish      also publish every imported route that has a line. Routes without one stay drafts.
 *
 * Safe to run again: routes imported before are found, not duplicated, and a route that already has a line (or is
 * published) is left alone.
 */
class PsvImportTa extends Command
{
    protected $signature = 'bentorm:psv-import-ta
        {--save : create the routes as drafts}
        {--draw : draft each line from its description (implies --save)}
        {--redraw : draw again over lines drawn before (never over published routes)}
        {--publish : publish each imported route that has a line, so riders are offered it (implies --draw)}
        {--only= : zr or minibus}
        {--route= : one route code as on the site, e.g. 10 or 3C}
        {--limit=0 : stop after this many routes}
        {--fare=0 : fare to put on new routes}
        {--area= : service area id for new routes}
        {--show : print the text the import sees on each page (for checking)}
        {--delay=400 : pause between pages, in milliseconds}';

    protected $description = 'Import Transport Authority ZR and minibus routes as drafts, optionally drafting their lines';

    public function handle(PsvTaImporter $importer): int
    {
        $publish = (bool) $this->option('publish');
        $draw = $this->option('draw') || $this->option('redraw') || $publish;
        $save = $this->option('save') || $draw;
        if ($draw && ! PsvRouteDrafter::configured()) {
            $this->error('Google Maps is not set up on this server (GOOGLE_MAPS_SERVER_KEY), so lines cannot be drawn.');

            return self::FAILURE;
        }
        $operators = array_keys(PsvTaImporter::LISTS);
        if ($only = $this->option('only')) {
            if (! in_array($only, $operators, true)) {
                $this->error('--only must be zr or minibus.');

                return self::FAILURE;
            }
            $operators = [$only];
        }
        $areaId = $this->option('area') !== null ? (int) $this->option('area') : null;
        if ($areaId === null) {
            $areas = ServiceArea::query()->where('type', 'service')->pluck('id');
            $areaId = $areas->count() === 1 ? (int) $areas->first() : null;
        }

        $list = [];
        foreach ($operators as $operator) {
            try {
                $found = $importer->index($operator);
            } catch (\Throwable $e) {
                $this->error("Could not read the {$operator} list: ".$e->getMessage());

                return self::FAILURE;
            }
            $this->info(count($found)." {$operator} routes listed.");
            $list = array_merge($list, $found);
        }
        if ($code = $this->option('route')) {
            $list = array_values(array_filter($list, fn ($r) => strcasecmp($r['code'], (string) $code) === 0));
        }
        if (($limit = (int) $this->option('limit')) > 0) {
            $list = array_slice($list, 0, $limit);
        }
        if (! $list) {
            $this->warn('No routes to import.');

            return self::SUCCESS;
        }

        $totals = ['read' => 0, 'unreadable' => 0, 'created' => 0, 'drawn' => 0, 'skipped' => 0, 'flagged' => 0, 'published' => 0, 'held' => 0];
        foreach ($list as $n => $item) {
            if ($n > 0 && (int) $this->option('delay') > 0) {
                usleep((int) $this->option('delay') * 1000);
            }
            $tag = "[{$item['operator']} {$item['code']}]";
            try {
                if ($this->option('show')) {
                    $this->line("--- {$item['url']}");
                    foreach ($importer->rawLines($item['url']) as $l) {
                        $this->line('  | '.$l);
                    }
                }
                $page = $importer->page($item['url']);
            } catch (\Throwable $e) {
                $totals['unreadable']++;
                $this->warn("{$tag} page could not be read: ".$e->getMessage());

                continue;
            }
            $r = ['operator' => $item['operator'], 'code' => $item['code'], 'number' => $page['number'], 'name' => $page['name'] ?: $item['name'],
                'terminal' => $page['terminal'], 'description' => $page['description']];
            if (! $r['description']) {
                $totals['unreadable']++;
                $this->warn("{$tag} {$r['name']}: no description found on the page.");

                continue;
            }
            $totals['read']++;
            $parsed = PsvRouteDrafter::parse($r['description']);
            $ways = PsvTaImporter::directions($r['description']);
            $this->line(sprintf('%s %s | number %s | %s (%d places)%s', $tag, $r['name'] ?? '?', $r['number'] ?? '?', $ways['out'], count($parsed['outbound']),
                isset($ways['back']) ? sprintf(' | %s (%d places%s)', $ways['back'], count($parsed['return']), $parsed['return'] ? '' : ': none given') : ''));
            if (! $save) {
                $this->line('    '.$r['description']);

                continue;
            }
            $saved = $importer->save($r, (float) $this->option('fare'), $areaId);
            $totals['created'] += $saved['created'];
            if ($draw) {
                $res = $importer->draw($saved['out'], $saved['back'], (bool) $this->option('redraw'));
                $totals['drawn'] += $res['drawn'];
                $totals['skipped'] += $res['skipped'];
                foreach ($res['problems'] as $p) {
                    $totals['flagged']++;
                    $this->line("    ! {$p}");
                }
            }
            if ($publish) {
                foreach (array_filter([$saved['out'], $saved['back']]) as $route) {
                    $route->refresh();
                    if ($route->isPublished()) {
                        continue;
                    }
                    if ($route->publishProblems()) {
                        $totals['held']++;
                        $this->line("    ! not published ({$route->direction}): it has no line.");

                        continue;
                    }
                    $route->update(['status' => 'published']);
                    $totals['published']++;
                }
            }
        }

        $this->line('');
        $this->info("Read {$totals['read']} routes; {$totals['unreadable']} could not be read.");
        if ($save) {
            $this->info("Created {$totals['created']} draft routes (the way out and the way back of each).");
        } else {
            $this->info('Nothing was saved (this was a check only).');
        }
        if ($draw) {
            $this->info("Drew {$totals['drawn']} lines; left {$totals['skipped']} alone (already drawn or published); {$totals['flagged']} have a note to check.");
        }

        if ($publish) {
            $this->info("Published {$totals['published']} routes; {$totals['held']} kept as drafts because they have no line.");
        }

        return self::SUCCESS;
    }
}
