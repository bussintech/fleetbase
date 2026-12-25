<?php

namespace App\Console\Commands;

use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\Company;
use Illuminate\Console\Command;

/**
 * Imports eating places as an internal prospect list for atethat: Fleet-Ops vendors with the
 * status "prospect", seen only in the administration. Nothing is shown to customers, and no
 * place is presented as a partner until it has signed up.
 *
 * Running it again skips places already imported, so it is safe to repeat.
 */
class ImportProspects extends Command
{
    protected $signature = 'atethat:import-prospects
        {company : The company public id or uuid}
        {--file= : CSV file (required; keep the list itself out of this public repository)}
        {--dry-run : Show what would be imported without saving}';

    protected $description = 'Import eating places as an internal prospect list (status: prospect, not signed up)';

    public const STATUS = 'prospect';

    public function handle(): int
    {
        $company = Company::where('public_id', $this->argument('company'))->orWhere('uuid', $this->argument('company'))->first();
        if (!$company) {
            $this->error('Company not found.');

            return self::FAILURE;
        }

        $file = $this->option('file');
        if (!$file) {
            $this->error('Give the CSV file with --file=.');

            return self::FAILURE;
        }

        $rows = static::readCsv($file);
        if ($rows === null) {
            $this->error("Cannot read {$file}.");

            return self::FAILURE;
        }

        $created = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            if (Vendor::where('company_uuid', $company->uuid)->where('name', $row['navn'])->exists()) {
                $skipped++;
                continue;
            }

            if ($this->option('dry-run')) {
                $this->line("Would import: {$row['navn']} ({$row['type']}) " . ($row['adresse'] ?: '[address missing]'));
                $created++;
                continue;
            }

            $place = null;
            if ($row['adresse'] !== '') {
                $place = Place::create([
                    'company_uuid' => $company->uuid,
                    'name'         => $row['navn'],
                    'street1'      => $row['adresse'],
                    'postal_code'  => $row['postnr'],
                    'city'         => $row['by'],
                    'country'      => 'DK',
                    // Not geocoded here; the address can be looked up in the administration.
                    'location'     => new Point(0, 0),
                    'meta'         => ['atethat_prospect' => true, 'needs_geocoding' => true],
                ]);
            }

            Vendor::create([
                'company_uuid' => $company->uuid,
                'place_uuid'   => $place?->uuid,
                'name'         => $row['navn'],
                'type'         => 'restaurant',
                'status'       => self::STATUS,
                'country'      => 'DK',
                'notes'        => 'Emne – ikke tilmeldt atethat. Type: ' . $row['type'] . '. Kilde: ' . $row['kilde'] . ($row['adresse'] === '' ? '. Adresse mangler.' : '.'),
                'meta'         => [
                    'atethat_prospect' => true,
                    'signed_up'        => false,
                    'cuisine'          => $row['type'],
                    'source'           => $row['kilde'],
                ],
            ]);
            $created++;
        }

        $this->info(($this->option('dry-run') ? 'Would import' : 'Imported') . " {$created}, skipped {$skipped} already there.");

        return self::SUCCESS;
    }

    /**
     * Rows as arrays keyed by the header, with every value trimmed. Null when the file can't be read.
     *
     * @return array<int, array<string, string>>|null
     */
    public static function readCsv(string $file): ?array
    {
        if (!is_readable($file) || !($handle = fopen($file, 'r'))) {
            return null;
        }

        $header = array_map('trim', fgetcsv($handle) ?: []);
        $rows   = [];
        while (($values = fgetcsv($handle)) !== false) {
            if ($values === [null] || count($values) !== count($header)) {
                continue;
            }
            $row = array_combine($header, array_map(fn ($v) => trim((string) $v), $values));
            if (($row['navn'] ?? '') !== '') {
                $rows[] = $row;
            }
        }
        fclose($handle);

        return $rows;
    }
}
