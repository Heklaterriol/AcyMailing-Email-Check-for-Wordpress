# AcyMailing E-Mail Check

A WordPress plugin that finds suspicious AcyMailing subscribers and can reject obvious junk at signup. It uses no paid service and never sends subscriber data to a verification provider. Only DNS lookups for e-mail domains are made.

## Requirements

- WordPress (6.2 or later recommended)
- PHP 7.4 or later
- AcyMailing
- Optional: PHP `intl` extension for internationalised domain names

## Installation

1. Back up your database.
2. Go to **Plugins > Add New > Upload Plugin** and upload `acym-email-check.zip`.
3. Activate the plugin.
4. Open **Tools > AcyMailing E-mail Check**.

## Usage

Click **Start scan**. Subscribers whose score reaches the threshold (default 40) are listed with name, activation and confirmation status, registration date and the reasons. The e-mail address links to the subscriber in AcyMailing (new tab). Keep the page open until the scan has finished. Each new scan rebuilds the list.

Select entries and choose:

- **Mark as safe**: skipped in future scans until the address changes. The mark can be removed on the *Safe* tab.
- **Deactivate**: deactivates the subscriber in AcyMailing.
- **Delete**: permanently deletes the subscriber through AcyMailing.

For a first run, review a sample of the list and deactivate rather than delete.

Other tabs: **Single test** (rates one address as an unconfirmed subscriber without clicks or bounces) and **Log**.

## Scoring

The score is capped at 100.

| Check | Points |
|---|---|
| Invalid syntax | 100, no further checks |
| Domain accepts no e-mail (no MX, A or AAAA record, or null MX) | 100, no further checks |
| Matches your blocklist, forbidden name word or maximum name length | 100 |
| Disposable domain or subdomain of one | 60 |
| Link in name | 60 |
| Recorded bounce | 30 each, max. 60 |
| Common domain typo | 50 |
| Many dots in the local part | 40 |
| Name looks random | 30 |
| Long consonant sequence | 25 |
| Hardly any vowels | 20 |
| Many digits | 15 |
| Not confirmed | 15 |
| Role address (info@, admin@ ...) | 10 |

If a subscriber has clicked a link, the pattern checks (dots, consonants, vowels, digits, role address, random name, not confirmed) are ignored. Exceptions from your list are never flagged.

## Settings

- Threshold
- Exceptions (addresses or domains)
- Blocked addresses, domains or endings such as `.ru`
- Additional disposable domains
- Forbidden words in names, maximum name length
- Signup protection for AcyMailing, and for WordPress/WooCommerce registrations (both off by default)
- Scheduled scan: off, weekly or monthly, with optional e-mail to the administrator
- Log retention in days (default 90)

Signup protection rejects only clear cases: invalid syntax, domain without e-mail, disposable domain, link in name and your own rules. Logged-in administrators are not checked in AcyMailing. For WordPress registrations the username is checked as the name.

Scheduled scans never deactivate or delete anyone. They rely on WP-Cron.

## Limitations

- A result is an indication, not proof. Mailbox existence and catch-all domains are not checked.
- DNS results are cached for 24 hours. If the resolver cannot even resolve `gmail.com`, the domain check is skipped.
- The bundled disposable domain list is only updated with new plugin versions.

## Privacy and data

The plugin stores e-mail addresses (and names in the result list) in its own tables: `aec_results`, `aec_whitelist` and `aec_log`. Result and safe entries of deleted or changed subscribers are removed by a daily cleanup. Log entries are kept for the configured period, even if the subscriber has been deleted. Deleting the plugin removes its tables and settings.

## Languages

English, and German for all `de_*` locales. Translation files are in `languages/`.

## Credits and licence

Disposable domains: [disposable-email-domains](https://github.com/disposable-email-domains/disposable-email-domains) (CC0).

Licence: GPL-2.0-or-later.
