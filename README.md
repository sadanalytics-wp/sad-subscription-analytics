# Sad Subscription Analytics (SadAnalytics)

Subscription analytics for WordPress. Connect your payment provider once and SadAnalytics turns your billing data into the numbers that actually run a subscription business: MRR, churn, LTV, retention, and more, all inside wp-admin.

SadAnalytics reads your data on a background schedule and stores pre calculated results, so your dashboards load instantly and your site's front end is never touched.

- **Version:** 1.3.5
- **Requires WordPress:** 6.9 or higher
- **Requires PHP:** 7.4 or higher
- **Database:** MySQL 5.7+ or MariaDB 10.2+
- **Scope:** single site (Multisite is not supported)
- **License:** GPL-2.0-or-later

---

## What it does

**Headline metrics**
- MRR (monthly recurring revenue) and ARR
- Subscriptions (active, trialing and past due)
- Customers: everyone with a subscription or a payment on record from a provider you have not disconnected
- Average LTV (lifetime value)
- ARPU (average revenue per paying customer), on the Dashboard and in the weekly digest
- Churn rate, split into voluntary and involuntary
- Net revenue retention (NRR)
- Failed payment recovery rate and revenue at risk

**Trends and movement**
- 12 month MRR trend
- Renewals coming up on the dashboard: how many subscriptions renew in the next 7, 30 or 90 days, or dates you pick, and the cash expected from those billed in your primary currency
- Period comparisons on the dashboard: see MRR, subscriptions and customers against last month, the same month last year, or a month you pick (the other headline numbers build their history from the first sync onward)
- A "what changed" view for any period: new, reactivation, expansion, contraction, and churn
- Cohort retention by first-payment month

**Lists and detail**
- Customers, with WordPress user matching, and a per customer drawer
- Transactions, with signed amounts and filters
- Filter Customers and Subscriptions by several statuses at once
- Trial to paid conversions (from provider trials and WordPress signups)

**Beyond the provider**
- Detected subscriptions: SadAnalytics spots recurring payments that the provider did not model as a subscription and counts them toward your real MRR
- Multi currency: headline metrics and report totals are converted to your primary currency, using exchange rates from freecurrencyapi.com with a free key you add in Settings (without a key, amounts in other currencies are left out and a note says so). On the Dashboard, only your primary currency counts toward cash collected, MRR churn and expected renewal cash.

**Operations**
- Weekly email digest of the key numbers
- Onboarding wizard (connect, pick your trial roles, set a revenue target, then sync)
- Diagnostics tab with a grouped error log
- GDPR personal data export and erase
- Exempted accounts: list email addresses (your own test accounts, say) and SadAnalytics removes everything it holds for them, on save and again after every sync

---

## Sad Subscription Analytics Pro

Sad Subscription Analytics Pro is a separate paid plugin. It adds CSV export, an upcoming payments report, manual payments, access control and membership-plugin connectors:

- **CSV export** on the Customers, Subscriptions and Transactions lists and on every report except Cohorts, so you can open your numbers in a spreadsheet.
- **Upcoming payments report:** what's due, what's overdue and what's coming, across all your sources.
- **Access control:** choose who can see SadAnalytics, with view-only access for people who aren't administrators. Without Sad Subscription Analytics Pro, every administrator can see SadAnalytics.
- **Paid Memberships Pro connector:** brings in members who pay offline, by check or by bank transfer, so that revenue counts alongside your Stripe data. Orders paid by card through Stripe are left out, because they already arrive through your Stripe connection, so nothing is counted twice. Imported members show up under their own source, PMPro Offline, with its own option in the Source filter on the Customers, Subscriptions and Transactions lists and on Upcoming Payments.
- **WooCommerce Subscriptions connector (planned, no date yet):** it would read your subscriptions straight from WooCommerce, so a new subscriber would count from their first payment instead of their third.
- **Manual payments:** record subscriptions and one-off sales by hand, mark renewals paid, or import many at once from a CSV file, so bank transfers and invoices count too.

Sad Subscription Analytics Pro comes with a 30-day money-back guarantee. Buy it at https://sadanalytics.com/pricing/, then download it and upload it under Plugins, Add Plugin. When you activate your Sad Subscription Analytics Pro license, Freemius, which handles the license, connects this plugin to your Freemius account too (see Privacy and data below). If a license lapses, your numbers stay live and the sync keeps running. Sad Subscription Analytics Pro users also get email support.

---

## Requirements

- WordPress 6.9+ on PHP 7.4+
- MySQL 5.7+ or MariaDB 10.2+ (the analytics use JSON functions)
- A single site install (not Multisite)
- A payment provider account. SadAnalytics ships with **Stripe** and accepts either a standard secret key (`sk_...`) or a restricted key (`rk_...`) with read access to Customers, Subscriptions, Charges, Invoices and **Prices** (add Products too if you want plan names to show). A read only restricted key is recommended.

The bundled Stripe SDK is namespace isolated, so SadAnalytics can run alongside other plugins that use Stripe.

---

## Installation

1. Download the release ZIP from https://sadanalytics.com/download/ and upload it under Plugins, Add Plugin, Upload Plugin, or unpack it into `wp-content/plugins/`, which creates the `sad-subscription-analytics` folder. Use that release ZIP rather than the ZIP from GitHub's "Download ZIP" button, which unpacks into a folder with a different name.
2. Activate it. SadAnalytics creates its database tables on activation and keeps their **structure** up to date automatically on later updates. Provider data already synced (customers, subscriptions, payments, invoices) is not re-derived, so an accuracy fix in a later version applies to newly synced data. A few upgrades backfill internal bookkeeping columns.
3. Open **SadAnalytics** in the admin menu. On first run, Freemius's opt-in screen appears first; opt in or skip it (SadAnalytics works the same either way), and the onboarding wizard opens.

## Getting started

1. **Connect** your provider in the wizard (paste your Stripe key). SadAnalytics detects test or live mode from the key.
2. **Pick your trial roles.** Choose the WordPress roles (such as Subscriber) that represent a free or trial member, so SadAnalytics can count trial to paid conversions from WordPress signups. You can skip this step.
3. **Set a monthly revenue target.** The Dashboard then shows the gap to it. You can skip this step, and change or remove the target later in Settings.
4. **Sync.** Choose how much history to pull (default 24 months) and start the first sync. It runs in the background and may take a few minutes depending on volume; you can close the wizard and keep working.
5. When the sync finishes, the **Dashboard** is populated. After that, SadAnalytics syncs on a schedule you choose (manual, every 6 hours, every 12 hours, or daily). Whichever you choose, manual included, it also runs a full re-sync once a month to catch older refunds and changes.

---

## Privacy and data

SadAnalytics stores billing data (customers, subscriptions, payments, invoices) in your own WordPress database. Provider API keys are encrypted at rest with AES-256-GCM. SadAnalytics sends your billing and customer records to no outside service. The weekly digest, if you turn it on, emails your headline numbers to the recipients you choose.

SadAnalytics talks to these outside services:

- **Stripe**, your payment provider, to read your billing data with the key you enter. [Terms](https://stripe.com/legal/ssa), [Privacy Policy](https://stripe.com/privacy).
- **freecurrencyapi.com**, only if your site bills in more than one currency and you add a key in Settings: SadAnalytics sends the key and your primary currency code, and gets exchange rates back. [Terms](https://freecurrencyapi.com/terms-of-service/), [Privacy Policy](https://freecurrencyapi.com/privacy-policy/).
- **Sentry**, the plugin developer's error tracker, for diagnostic error reports (below). [Terms](https://sentry.io/terms/), [Privacy Policy](https://sentry.io/privacy/).
- **Freemius**, which powers an opt-in screen. If you skip it, Freemius receives nothing from this plugin until you opt in later or activate Sad Subscription Analytics Pro with the key from your purchase. That connects this plugin to Freemius under the account you bought it with: Freemius then receives this plugin's version, the Freemius code's version and whether the plugin is active, with your site's web address, title, language and WordPress and PHP versions. If you had not yet answered the opt-in screen, it also receives what an opt-in sends, including the list of your plugins and themes. If you opt in, Freemius receives your site's basic details (web address and title, WordPress and PHP versions, language), SadAnalytics' version, the Freemius code's version, whether SadAnalytics is active, your WordPress user's name and email, and, unless you switch it off, the list of your plugins and themes. It never receives the billing data SadAnalytics stores. You can skip the opt-in, and SadAnalytics works the same. Once this plugin is connected, you can change what it shares with the Opt Out or Opt In link under Sad Subscription Analytics on the Plugins page, or disconnect the site from your account page, which Settings, Diagnostics links to. [Terms](https://freemius.com/terms/), [Privacy Policy](https://freemius.com/privacy/).

Requests to freecurrencyapi.com and Sentry also carry your site's web address and WordPress version, which WordPress adds by default; requests to Freemius carry your site's web address, which the bundled Freemius code adds.

**Diagnostic error reporting is off by default.** You can turn it on in Settings, on the Diagnostics tab, under Error reporting. While it is on, when an error occurs inside the plugin, a report is sent to Sentry so it can be fixed. A report describes the error and can quote an ID from your payment provider. Before it is sent, email addresses, Stripe secret and restricted keys, your Stripe account ID and your server's WordPress and plugin folder paths are removed from its text, and fields named for personal data or secrets (such as first, last and customer names, emails, phone numbers, addresses, passwords and API keys) are blanked. You can turn it off again at any time.

The Diagnostics tab and a personal data exporter / eraser (under Tools, Export Personal Data and Erase Personal Data) help you meet GDPR requests.

---

## For developers

- **Architecture:** a provider abstraction (Stripe ships first) feeds an asynchronous sync pipeline. Its batches run as Action Scheduler actions. A once-a-minute WP-Cron tick, and SadAnalytics' own sync driver on SadAnalytics' admin pages while a sync is running, also run them directly, and when an admin starts a sync, the AJAX request that starts it normally runs each provider's first batch. None of this happens inside a page render. Fetched data is normalized into `wp_sadanalytics_*` tables, then derived metrics, cohorts, pattern detection, and user matching run as separate background stages. Reports and the Dashboard never query a provider directly; they read what SadAnalytics has synced and stored.
- **Extensibility:** meaningful actions and data transformations expose `do_action()` / `apply_filters()` hooks, all namespaced `sadanalytics_*`. New sources register through the provider interface, and **Stripe** ships with the plugin.
- **Tech:** vanilla PHP admin partials, a small amount of jQuery and vanilla JS, Chart.js for charts. No build step, no React.
- **Source:** each release is published on GitHub at https://sadanalytics.com/github. That repository holds only the released code and does not take issues or pull requests; report bugs at https://sadanalytics.com/support/.
- **Security problems:** report them privately by email to support@sadanalytics.com, as the security policy at https://github.com/sadanalytics-wp/sad-subscription-analytics/blob/main/SECURITY.md describes, and please do not post them anywhere public.
- **Tests:** two PHPUnit suites (pure logic, and real-MySQL integration) live in the developer's private repository, not in the release ZIP or its GitHub copy.

### Technical reference

The detailed technical reference (database tables and versions, the hooks reference, cron events, the sync chain, data-accuracy rules and known issues) is kept by the developer and is not published. This README is the public, high-level overview.

---

## License

GPL-2.0-or-later. Copyright Sadik Bhimani. See [https://www.gnu.org/licenses/gpl-2.0.html](https://www.gnu.org/licenses/gpl-2.0.html).
