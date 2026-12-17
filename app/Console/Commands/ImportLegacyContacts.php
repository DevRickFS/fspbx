<?php

namespace App\Console\Commands;

use App\Services\LegacyContactImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ImportLegacyContacts extends Command
{
    protected $signature = 'contacts:import-legacy
        {--domain= : Domain name or UUID to import}
        {--all-domains : Import every domain that has legacy contacts}
        {--country= : ISO 3166-1 alpha-2 country code (--domain: overrides the domain setting; --all-domains: fallback for domains without their own setting)}
        {--dry-run : Read and report without writing anything}
        {--refresh : Update existing rows whose mapped content differs from the legacy data}';

    protected $description = 'Copy legacy address book (v_contacts) rows into the native contact tables';

    public function getHelp(): string
    {
        return implode("\n", [
            __('1. Run with --dry-run and review the report; nothing is written.'),
            __('2. Run again without --dry-run to import; it is safe to repeat.'),
            __('3. Use --refresh to update existing rows whose mapped data changed.'),
        ]);
    }

    public function handle(LegacyContactImporter $importer): int
    {
        $domainOption = $this->option('domain');
        $allDomains = (bool) $this->option('all-domains');
        $countryOption = $this->option('country');
        $country = $countryOption === null ? null : (string) $countryOption;
        $dryRun = (bool) $this->option('dry-run');
        $refresh = (bool) $this->option('refresh');

        if ($allDomains && $domainOption !== null) {
            $this->error(__('Options --domain and --all-domains cannot be used together.'));

            return self::FAILURE;
        }

        if (! $allDomains && ($domainOption === null || trim((string) $domainOption) === '')) {
            $this->error(__('Pass either --domain=<name> or --all-domains.'));

            return self::FAILURE;
        }

        if ($allDomains) {
            return $this->handleAllDomains($importer, $country, $dryRun, $refresh);
        }

        $domain = (string) $domainOption;

        try {
            $report = $importer->run($domain, $country, $dryRun, $refresh);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(__('Country: :country (source: :source)', [
            'country' => $report['country'],
            'source' => $report['country_source'] === '--country' ? '--country' : __('domain setting'),
        ]));

        foreach ($report['warnings'] as $warning) {
            $this->warn($warning);
        }

        if ($report['emails']['generic_values']) {
            $this->warn(__('All non-empty legacy e-mail addresses have the same value (generic values).'));
        }

        $this->table([__('Item'), __('Value')], $this->reportRows($report));

        return self::SUCCESS;
    }

    private function handleAllDomains(LegacyContactImporter $importer, ?string $country, bool $dryRun, bool $refresh): int
    {
        try {
            $domainNames = DB::table('v_domains as d')
                ->whereExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('v_contacts as c')
                        ->whereColumn('c.domain_uuid', 'd.domain_uuid');
                })
                ->orderBy('d.domain_name')
                ->pluck('d.domain_name')
                ->map(fn ($name) => (string) $name)
                ->all();

            $totalDomains = DB::table('v_domains')->count();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $mode = $dryRun ? 'dry-run' : ($refresh ? 'refresh' : 'real');
        $this->line(__('Mode: :mode', ['mode' => $mode]));

        $headers = [
            __('Domain'),
            __('Country (source)'),
            __('Status'),
            __('Contacts created'),
            __('Contacts already existing'),
            __('Contacts updated'),
            __('Contacts skipped (no identity)'),
            __('Organizations created'),
            __('Phones created'),
            __('Phones already existing'),
            __('E-mails created'),
            __('E-mails already existing'),
            __('Addresses created'),
        ];

        $rows = [];
        $warningsByDomain = [];
        $totals = array_fill(0, 10, 0);
        $failed = false;

        foreach ($domainNames as $domainName) {
            $settingCountry = $importer->domainCountrySetting($domainName);
            $countryForRun = $settingCountry !== null ? null : $country;

            try {
                $report = $importer->run($domainName, $countryForRun, $dryRun, $refresh);
            } catch (Throwable $e) {
                $failed = true;
                $rows[] = array_merge([
                    $domainName,
                    $this->countryLabel($settingCountry, $country),
                    'FAILED: ' . $e->getMessage(),
                ], array_fill(0, 10, '-'));

                continue;
            }

            $source = $report['country_source'] === '--country' ? '--country' : __('domain setting');
            $metrics = [
                $report['contacts']['created'],
                $report['contacts']['existing'],
                $report['contacts']['updated'],
                $report['contacts']['skipped_no_identity'],
                $report['organizations']['created'],
                $report['phones']['created'],
                $report['phones']['existing'],
                $report['emails']['created'],
                $report['emails']['existing'],
                $report['addresses']['created'],
            ];

            foreach ($metrics as $index => $value) {
                $totals[$index] += $value;
            }

            $rows[] = array_merge([
                $domainName,
                $report['country'] . ' (' . $source . ')',
                'ok',
            ], $metrics);

            if ($report['warnings'] !== []) {
                $warningsByDomain[$domainName] = $report['warnings'];
            }
        }

        $rows[] = array_merge([__('Total'), '-', '-'], $totals);

        $this->table($headers, $rows);

        $withoutContacts = max(0, $totalDomains - count($domainNames));
        $this->line(__('Domains without legacy contacts: :count', ['count' => $withoutContacts]));

        foreach ($warningsByDomain as $domainName => $warnings) {
            foreach ($warnings as $warning) {
                $this->warn($domainName . ': ' . $warning);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function countryLabel(?string $settingCountry, ?string $countryOption): string
    {
        if ($settingCountry !== null) {
            return strtoupper($settingCountry) . ' (' . __('domain setting') . ')';
        }

        if ($countryOption !== null) {
            $value = strtoupper(trim($countryOption));

            return ($value === '' ? '-' : $value) . ' (--country)';
        }

        return '-';
    }

    /**
     * @return array<int, array{0: string, 1: string|int}>
     */
    private function reportRows(array $report): array
    {
        $contacts = $report['contacts'];
        $organizations = $report['organizations'];
        $phones = $report['phones'];
        $emails = $report['emails'];
        $addresses = $report['addresses'];

        $rows = [
            [__('Country'), $report['country']],
            [__('Country source'), $report['country_source'] === '--country' ? '--country' : __('domain setting')],
            [__('Mode'), $report['mode']],
            [__('Contacts read'), $report['read']['contacts']],
            [__('Phones read'), $report['read']['phones']],
            [__('E-mails read'), $report['read']['emails']],
            [__('Addresses read'), $report['read']['addresses']],

            [__('Contacts created'), $contacts['created']],
            [__('Contacts already existing'), $contacts['existing']],
            [__('Contacts updated'), $contacts['updated']],
            [__('Contacts unchanged'), $contacts['unchanged']],
            [__('Contacts skipped (no identity)'), $contacts['skipped_no_identity']],
            [__('Skipped contact UUIDs'), implode(', ', $contacts['skipped_no_identity_uuids']) ?: '-'],
            [__('Contact conflicts'), $contacts['conflicts']],
            [__('Contact conflict UUIDs'), implode(', ', $contacts['conflict_uuids']) ?: '-'],
            [__('Contacts with extra note fields'), $contacts['notes_with_extra_fields']],
            [__('Truncated contact fields'), $contacts['truncated_fields']],

            [__('Organizations created'), $organizations['created']],
            [__('Organizations reused'), $organizations['reused']],
            [__('Contacts linked to organizations'), $organizations['linked_contacts']],

            [__('Phones created'), $phones['created']],
            [__('Phones already existing'), $phones['existing']],
            [__('Phones updated'), $phones['updated']],
            [__('Phones unchanged'), $phones['unchanged']],
            [__('Phones normalized (E.164)'), $phones['normalized']],
            [__('Phones invalid kept (digits only)'), $phones['invalid_kept']],
            [__('Phones empty skipped'), $phones['empty_skipped']],
            [__('Phones from skipped contacts'), $phones['skipped_contact']],
            [__('Phone orphans'), $phones['orphans']],
            [__('Extensions ignored'), $phones['extensions_ignored']],
            [__('Phones label mobile'), $phones['labels']['mobile']],
            [__('Phones label work'), $phones['labels']['work']],
            [__('Phones label fax'), $phones['labels']['fax']],
            [__('Repeated phone numbers'), $phones['repeated_numbers']],
            [__('Phones beyond the first occurrence'), $phones['phones_beyond_first']],
            [__('Phones involved in repeats'), $phones['phones_in_repeated']],
            [__('Phone conflicts'), $phones['conflicts']],
            [__('Phone conflict UUIDs'), implode(', ', $phones['conflict_uuids']) ?: '-'],
            [__('Top legacy phone labels'), $this->formatTopLabels($phones['top_labels'])],

            [__('E-mails imported'), $emails['created']],
            [__('E-mails already existing'), $emails['existing']],
            [__('E-mails updated'), $emails['updated']],
            [__('E-mails unchanged'), $emails['unchanged']],
            [__('E-mails empty skipped'), $emails['empty_skipped']],
            [__('E-mails from skipped contacts'), $emails['skipped_contact']],
            [__('E-mail orphans'), $emails['orphans']],
            [__('E-mails invalid'), $emails['invalid']],
            [__('Repeated e-mail addresses'), $emails['repeated_addresses']],
            [__('E-mail rows beyond the first occurrence'), $emails['rows_beyond_first']],
            [__('E-mail generic values'), $emails['generic_values'] ? __('yes') : __('no')],
            [__('E-mail conflicts'), $emails['conflicts']],
            [__('E-mail conflict UUIDs'), implode(', ', $emails['conflict_uuids']) ?: '-'],

            [__('Addresses imported'), $addresses['created']],
            [__('Addresses already existing'), $addresses['existing']],
            [__('Addresses updated'), $addresses['updated']],
            [__('Addresses unchanged'), $addresses['unchanged']],
            [__('Addresses skipped'), $addresses['skipped']],
            [__('Addresses from skipped contacts'), $addresses['skipped_contact']],
            [__('Address orphans'), $addresses['orphans']],
            [__('Address conflicts'), $addresses['conflicts']],
            [__('Address conflict UUIDs'), implode(', ', $addresses['conflict_uuids']) ?: '-'],
        ];

        foreach ($report['not_imported'] as $table => $count) {
            $rows[] = [__('Not imported (:table)', ['table' => $table]), $count];
        }

        return $rows;
    }

    /**
     * @param  array<int, array{label: string, count: int}>  $topLabels
     */
    private function formatTopLabels(array $topLabels): string
    {
        if ($topLabels === []) {
            return '-';
        }

        return implode(', ', array_map(function (array $item) {
            $label = $item['label'] === '' ? __('(empty)') : $item['label'];

            return $label . ': ' . $item['count'];
        }, $topLabels));
    }
}
