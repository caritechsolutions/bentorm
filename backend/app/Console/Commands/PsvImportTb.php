<?php

namespace App\Console\Commands;

use App\Models\ServiceArea;
use App\Services\Psv\PsvTbImporter;
use App\Support\PsvGeometry;
use Illuminate\Console\Command;

/**
 * Imports the Transport Board's bus routes: number, direction, line, stops and timetable.
 *
 *   (no options)   read the data and list what was found. Nothing is saved.
 *   --save         create the routes as drafts.
 *   --publish      create them and publish each one that has a line and at least two stops.
 *   --refresh      also bring routes imported before up to date with the Board's data.
 *
 * Safe to run again: routes imported before are found, not duplicated.
 */
class PsvImportTb extends Command
{
    protected $signature = 'bentorm:psv-import-tb
        {--save : create the routes as drafts}
        {--publish : create the routes and publish those that are complete}
        {--refresh : update the line, stops and timetable of routes imported before}
        {--schools : include the school services (numbers starting SCH)}
        {--route= : one route number, e.g. 27}
        {--limit=0 : stop after this many routes}
        {--fare=0 : fare to put on new routes}
        {--area= : service area id for new routes}
        {--locator= : the public route map to read, if the Board changes it}';

    protected $description = 'Import Transport Board bus routes with their lines, stops and timetables';

    public function handle(PsvTbImporter $importer): int
    {
        $publish = (bool) $this->option('publish');
        $save = $publish || $this->option('save') || $this->option('refresh');
        try {
            $routes = PsvTbImporter::routes($importer->fetch($this->option('locator')));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $schools = count(array_filter($routes, fn ($r) => $r['school']));
        $this->info(count($routes)." routes in the Board's data, {$schools} of them school services.");
        if (! $this->option('schools')) {
            $routes = array_values(array_filter($routes, fn ($r) => ! $r['school']));
        }
        if (($only = $this->option('route')) !== null) {
            $routes = array_values(array_filter($routes, fn ($r) => strcasecmp($r['number'], (string) $only) === 0));
        }
        if (($limit = (int) $this->option('limit')) > 0) {
            $routes = array_slice($routes, 0, $limit);
        }
        $areaId = $this->option('area') !== null ? (int) $this->option('area') : null;
        if ($areaId === null) {
            $areas = ServiceArea::query()->where('type', 'service')->pluck('id');
            $areaId = $areas->count() === 1 ? (int) $areas->first() : null;
        }

        $totals = ['created' => 0, 'refreshed' => 0, 'kept' => 0, 'published' => 0, 'held' => 0, 'untimed' => 0];
        foreach ($routes as $r) {
            $t = $r['timetable'];
            $totals['untimed'] += $t ? 0 : 1;
            $this->line(sprintf('[%s] %s | %s | %.1f km | %d stops | departures Mon %d, Sat %d, Sun %d', $r['number'], $r['name'], $r['direction'] ?? '-',
                PsvGeometry::length($r['path']) / 1000, count($r['stops']), count($t[1] ?? []), count($t[6] ?? []), count($t[7] ?? [])));
            if (! $save) {
                continue;
            }
            $res = $importer->save($r, (float) $this->option('fare'), $areaId, (bool) $this->option('refresh'));
            $totals[$res['action']]++;
            $route = $res['route'];
            if ($publish && ! $route->isPublished()) {
                if ($route->publishProblems()) {
                    $totals['held']++;
                    $this->line('    ! not published: '.implode(' ', $route->publishProblems()));
                } else {
                    $route->update(['status' => 'published']);
                    $totals['published']++;
                }
            }
        }

        $this->line('');
        $this->info(count($routes)." routes read; {$totals['untimed']} have no timetable in the Board's data.");
        if (! $save) {
            $this->info('Nothing was saved (this was a check only).');

            return self::SUCCESS;
        }
        $this->info("Created {$totals['created']}; updated {$totals['refreshed']}; left {$totals['kept']} as they were (imported before).");
        if ($publish) {
            $this->info("Published {$totals['published']} routes; {$totals['held']} kept as drafts.");
        }

        return self::SUCCESS;
    }
}

