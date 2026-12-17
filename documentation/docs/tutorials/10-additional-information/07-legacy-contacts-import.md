---
id: legacy-contacts-import
title: Import Legacy Contacts
slug: /additional-information/legacy-contacts-import/
sidebar_position: 7
---

# Import Legacy Contacts

The `contacts:import-legacy` command copies contacts from the legacy FusionPBX address book (`v_contacts` and its phone, e-mail, and address tables) into the native contact tables. Use it after restoring or migrating the legacy tables into the FS PBX database.

## Prerequisite

The legacy `v_contacts*` tables must be present in the database with the restored data:

- `v_contacts`
- `v_contact_phones`
- `v_contact_emails`
- `v_contact_addresses`

The legacy tables are only read. They are not changed or deleted.

## Import in three steps

1. Preview the import without writing anything:

   ```bash
   php artisan contacts:import-legacy --all-domains --country=BR --dry-run
   ```

2. Review the per-domain table and totals. Each domain shows its country and source, status, and created, existing, updated, and skipped counts.

3. Run the real import:

   ```bash
   php artisan contacts:import-legacy --all-domains --country=BR
   ```

To import a single domain, pass `--domain=<name-or-uuid>` instead of `--all-domains`:

```bash
php artisan contacts:import-legacy --domain=example.com --country=BR --dry-run
```

## Country selection

- With `--all-domains`, `--country` is the default for domains that do not have their own enabled `country` setting. If a domain has its own enabled setting, that setting wins. If a domain has neither, that domain fails while the other domains continue importing.
- With `--domain`, `--country` overrides the domain setting and prints a warning when the two differ. When `--country` is omitted, the domain setting is used.

## Idempotency and refresh

The importer reuses the legacy row UUIDs, so it is safe to run the command again. Rows that already exist are left alone and reported as existing, which makes a second run create nothing.

Use `--refresh` only when you want existing native rows to be overwritten with the mapped legacy values again. Without `--refresh`, manual edits made in FS PBX are preserved; with `--refresh`, only rows whose mapped data differs from the legacy data are updated.

A failure in one domain does not stop the remaining domains. The failed domain is reported with `FAILED: <message>`, and the command exits with a non-zero code after processing all domains. Inside a domain, import runs in batches of 500; a failed batch is rolled back and stops that domain.

## What is not imported

The following legacy tables are counted in the detailed single-domain report but are not imported:

- contact relations
- contact URLs
- contact notes
- contact groups
- contact attachments
- contact users
- contact settings
- contact times

Some legacy contact fields (nickname, prefix, suffix, role, category, and website URL) are appended to the native contact notes as labeled lines. Phone extensions are ignored, and phone numbers that cannot be normalized to valid E.164 are kept with digits only.
