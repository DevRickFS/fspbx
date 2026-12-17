<?php

namespace App\Console\Commands;

use App\Services\LegacyContactImporter;
use Illuminate\Console\Command;
use Throwable;

class ImportLegacyContacts extends Command
{
    protected $signature = 'contacts:import-legacy
        {--domain= : Domain name or UUID (required)}
        {--country= : ISO 3166-1 alpha-2 country code, required when the domain has no country setting}
        {--dry-run : Read and report without writing anything}
        {--refresh : Update existing rows whose mapped content differs from the legacy data}';

    protected $description = 'Copy one domain\'s legacy address book (v_contacts) into the native contact tables';

    public function handle(LegacyContactImporter $importer): int
    {
        $domain = (string) ($this->option('domain') ?? '');
        $countryOption = $this->option('country');
        $country = $countryOption === null ? null : (string) $countryOption;
        $dryRun = (bool) $this->option('dry-run');
        $refresh = (bool) $this->option('refresh');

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
