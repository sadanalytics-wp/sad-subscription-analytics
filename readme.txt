=== Sad Subscription Analytics - MRR, Churn & LTV for Stripe ===
Contributors: sadikb
Tags: stripe, subscriptions, membership, mrr, churn
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.3.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

MRR, churn, LTV and cohorts from your Stripe payments, right inside WordPress. Calculated and stored on your own site.

== Description ==

Sad Subscription Analytics (SadAnalytics) shows the numbers that run a subscription business, right inside WordPress: monthly recurring revenue (MRR), churn, lifetime value (LTV) and retention. It reads your Stripe payments with a read-only key and matches every customer to their WordPress user.

No spreadsheets. No separate analytics service. Your billing data stays in your own WordPress database.

= Who it's for =

* **Membership sites** on Paid Memberships Pro, MemberPress, Restrict Content Pro and similar plugins
* **WooCommerce stores** that take subscription payments through the Stripe gateway
* **Courses, communities and SaaS products** that run on WordPress and bill through Stripe

= What you can see =

* **MRR and ARR**, with annual plans spread into a monthly figure
* **Churn**, split into customers who cancelled and payments that failed
* **Lifetime value and ARPU** (average revenue per paying customer)
* **Retention:** 90-day retention, net revenue retention, and cohorts by first-payment month
* **What changed:** new, reactivated, expanded, contracted and churned revenue for any period
* **Comparisons** with last month, the same month last year, or any month you pick
* **Failed payments:** revenue at risk, and how much of it came back
* **Reports:** Revenue, Reactivations, Payment Recovery and Trial Conversions
* **Customers, Subscriptions and Transactions**, with a drawer showing each customer's subscriptions and recent payments
* **A weekly email digest** of the numbers that matter
* **More than one currency**, converted to your main currency with a free exchange-rate key
* **Also:** a setup wizard, a target MRR, where your customers came from, exempted test accounts, and GDPR export and erase

= Recurring revenue Stripe doesn't count =

Some renewals reach Stripe as one-off charges: WooCommerce Subscriptions on the standard Stripe gateway, Payment Links with a one-time price, or a plan you charge by hand each month. A tool that counts only Stripe subscriptions misses that revenue.

SadAnalytics spots the pattern in those charges and counts them as detected subscriptions, each with its own badge.

= Works with =

Anything that bills through Stripe: Paid Memberships Pro, WooCommerce with the Stripe gateway, MemberPress, Restrict Content Pro, WP Simple Pay, Stripe Payment Links and more.

SadAnalytics is built to read more than one payment source. Today it reads Stripe; SadAnalytics Pro adds Paid Memberships Pro's offline payments and the payments you record by hand.

= Private and fast =

* **Read-only:** SadAnalytics never changes anything in your Stripe account.
* **Your data stays with you:** everything is calculated and stored in your own WordPress database.
* **No load on your visitors:** SadAnalytics adds no scripts, styles or remote calls to your site's pages, and syncs in the background.

= SadAnalytics Pro =

SadAnalytics Pro is a separate add-on. It adds CSV export, upcoming payments and access control, and payment sources beyond Stripe:

* **CSV export** on the Customers, Subscriptions and Transactions lists and on every report except Cohorts, so you can open your numbers in a spreadsheet.
* **Upcoming payments:** what's due, what's overdue and what's coming, across all your sources.
* **Access control:** choose who can see SadAnalytics, with view-only access for people who aren't administrators. Without SadAnalytics Pro, every administrator can see SadAnalytics.
* **Paid Memberships Pro connector:** brings in members who pay offline, by check or by bank transfer, so that revenue counts alongside your Stripe data. Orders paid by card through Stripe are left out, because they already arrive through your Stripe connection, so nothing is counted twice. Imported members show up under their own source, PMPro Offline, with its own option in the Source filter on the Customers, Subscriptions and Transactions lists and on Upcoming Payments.
* **WooCommerce Subscriptions connector (coming soon):** next in line after Paid Memberships Pro. It will read your subscriptions straight from WooCommerce, so a new subscriber counts from their first payment instead of their third.
* **Manual payments:** record subscriptions and one-off sales by hand, mark renewals paid, or import many at once from a CSV file, so bank transfers and invoices count too.

The free plugin is complete on its own. SadAnalytics Pro comes with a 30-day money-back guarantee. Buy it at [sadanalytics.com/pricing](https://sadanalytics.com/pricing/) or on the Add-Ons page under SadAnalytics, then download it and upload it under Plugins, Add New Plugin.

= Docs and guides =

* [Install and activate](https://sadanalytics.com/docs/install-and-activate/)
* [Create a restricted Stripe key](https://sadanalytics.com/docs/create-a-restricted-key/)
* [All docs](https://sadanalytics.com/docs/)

== Installation ==

1. In wp-admin, go to Plugins, Add New Plugin, search for "Sad Subscription Analytics", then install and activate it. Or upload the ZIP under Plugins, Add New Plugin, Upload Plugin.
2. Choose whether to opt in to update emails, occasional offers and basic usage sharing, or skip. SadAnalytics works the same either way.
3. Open **SadAnalytics** in the admin menu. The setup wizard asks for a Stripe API key. A restricted key with read access is enough, and if the key is missing a permission, the wizard tells you which one.
4. Start the first sync. It runs in the background and your dashboard fills in as it goes.

== Frequently Asked Questions ==

= Is SadAnalytics free? =

Yes. The free plugin is complete on its own. SadAnalytics Pro is a separate paid add-on for CSV export, Upcoming Payments, access control and payment sources beyond Stripe; if a Pro license lapses, your numbers stay live and the sync keeps running.

= Which Stripe key do I need? =

A restricted key with read access to customers, subscriptions, charges, invoices and prices; add products too so your plan names show. SadAnalytics never writes to your Stripe account, and a standard secret key also works. [Step-by-step guide](https://sadanalytics.com/docs/create-a-restricted-key/).

= Where is my data stored? =

In your own WordPress database. SadAnalytics reads from Stripe and calculates everything on your site; your billing and customer records aren't sent anywhere. The next question lists every outside service SadAnalytics can contact, and when.

= What outside services does SadAnalytics contact? =

SadAnalytics contacts these outside services. It never sends them the billing and customer records it stores.

**Stripe** (your payment provider). SadAnalytics reads your customers, subscriptions, charges, invoices, products and prices from the Stripe API with the key you enter, when you connect or test the key and on every sync. It only reads. [Terms](https://stripe.com/legal/ssa), [Privacy Policy](https://stripe.com/privacy).

**freecurrencyapi.com** (exchange rates). Used only if your site bills in more than one currency and you save a freecurrencyapi.com key in Settings. SadAnalytics sends that key and your main currency code, and gets exchange rates back. It does this when you save the key, and after a sync when no rates are stored yet, the stored rates are a day old, or your main currency has changed. If a request fails, SadAnalytics waits an hour before it tries again, or a day if the key was rejected. [Terms](https://freecurrencyapi.com/terms-of-service/), [Privacy Policy](https://freecurrencyapi.com/privacy-policy/).

**Sentry** (error reports). Off by default. If you turn on error reporting (Settings, Diagnostics), SadAnalytics sends a report when an error happens inside the plugin: the error message, where in the plugin it happened, what the plugin was doing, and the plugin and PHP versions. A report can quote an ID from your payment provider. Email addresses, Stripe secret keys, your Stripe account ID and your server's WordPress and plugin folder paths are removed from its text, and fields named for personal details or secrets are blanked, before it's sent. [Terms](https://sentry.io/terms/), [Privacy Policy](https://sentry.io/privacy/).

**Freemius** (opt-in and SadAnalytics Pro licensing). On activation SadAnalytics shows an opt-in screen. If you skip it, Freemius receives nothing unless you do one of these yourself: open the Add-Ons page under SadAnalytics, which asks Freemius for the list of add-ons and sends your site's web address; buy SadAnalytics Pro there, which sends Freemius's checkout your name and email, your site's address, title and language, and your WordPress, PHP and SadAnalytics versions, and connects the site to your Freemius account once you complete the purchase; or send the optional feedback form when you deactivate SadAnalytics. If you opt in, Freemius receives your site's web address and title, WordPress and PHP versions and language, SadAnalytics' version and whether it's active, your WordPress user's name and email, and, unless you untick it on that screen, the list of your plugins and themes. You can skip it, and SadAnalytics works the same. If you opted in, you can pause sharing with the Opt Out link under Sad Subscription Analytics on the Plugins page, or disconnect the site from your account page, which Settings, Diagnostics links to. [Terms](https://freemius.com/terms/), [Privacy Policy](https://freemius.com/privacy/).

Requests to freecurrencyapi.com and Sentry also carry your site's web address and WordPress version, which WordPress adds by default; requests to Freemius carry your site's web address, which the Freemius code adds.

The SadAnalytics privacy policy: [sadanalytics.com/privacy-policy](https://sadanalytics.com/privacy-policy/).

= Do I need an account? =

No. There's no SadAnalytics account to create. On activation you can opt in to update emails and usage sharing, or skip it, and SadAnalytics works the same either way.

= How long does the first sync take? =

Usually 2 to 10 minutes, depending on how much history you have. It reads the last 24 months by default (you can choose 3, 6, 12, 18 or 24) and runs in the background, so you can close the wizard while it works.

= Will it slow down my site? =

No. SadAnalytics adds nothing to the pages your visitors see, and its sync runs in the background with Action Scheduler at a pace your server can handle.

= Does it work with Paid Memberships Pro? =

Yes. SadAnalytics reads your members' card payments from Stripe and matches them to their WordPress users. If some members pay offline or by check, SadAnalytics shows how many, and the SadAnalytics Pro connector imports them.

= Does it work with WooCommerce Subscriptions? =

Yes, on the Stripe gateway. Each renewal reaches Stripe as a one-off charge, and SadAnalytics spots the subscription from its third matching payment. A WooCommerce Subscriptions connector for SadAnalytics Pro, coming soon, will read the subscriptions themselves, so they count from the first payment.

= Will my numbers match the Stripe dashboard? =

Not always, and each difference has a reason. SadAnalytics counts detected subscriptions, leaves out exempted test accounts, handles trials and paused subscriptions its own way, and converts currencies. [This guide](https://sadanalytics.com/docs/numbers-differ-from-stripe/) lists every rule.

= Does it work with multisite? =

No. SadAnalytics works on single WordPress sites and won't activate on a Multisite network.

= Is SadAnalytics made by Stripe? =

No. SadAnalytics is an independent plugin that reads your data through Stripe's API. It isn't made, endorsed or supported by Stripe.

= Who made SadAnalytics? =

I'm Sadik Bhimani, a WordPress developer who has built membership sites for clients since 2011. SadAnalytics started on a client's membership business whose revenue was split between Stripe and bank transfers.

= Is SadAnalytics a Baremetrics or ChartMogul alternative? =

Yes, for WordPress sites that bill through Stripe. Baremetrics and ChartMogul are hosted services built for SaaS teams; SadAnalytics works inside wp-admin, matches each customer to their WordPress user and keeps your data on your own site. Compare [SadAnalytics and Baremetrics](https://sadanalytics.com/alternatives/baremetrics/) or [SadAnalytics and ChartMogul](https://sadanalytics.com/alternatives/chartmogul/).

= Where can I get help? =

In the support forum here on WordPress.org, where every topic gets an answer. SadAnalytics Pro users also get email support. Details at [sadanalytics.com/support](https://sadanalytics.com/support/).

== Source code ==

Each release of SadAnalytics is also published on GitHub: [sadanalytics.com/github](https://sadanalytics.com/github). That repository holds only the released code and does not take issues or pull requests, so please report bugs in the support forum here.

SadAnalytics' own code is not minified. Two bundled libraries ship compiled files, and their readable source is public:

* **Chart.js 4.6.1** (MIT license) draws SadAnalytics' charts. It ships as a minified file with its source map. Source: [github.com/chartjs/Chart.js](https://github.com/chartjs/Chart.js/tree/v4.6.1), tag v4.6.1.
* **The Freemius SDK 2.13.5** runs the opt-in screen, the Add-Ons page, the account page and the deactivation feedback form. Its scripts and stylesheets are compiled. Source: [github.com/Freemius/wordpress-sdk](https://github.com/Freemius/wordpress-sdk/tree/2.13.5), tag 2.13.5.

== Screenshots ==

1. The dashboard. MRR, subscriptions, customers, lifetime value, revenue at risk and retention, with MRR, subscriptions and customers compared with last month.
2. What changed over any period you pick: cash collected, new customers, cancellations, and where your MRR went up or down.
3. Revenue and MRR month by month, split into new, reactivated, expanded, contracted and churned.
4. Cohorts. Out of the members who joined each month, how many are still paying at 1, 3, 6 and 12 months.
5. Every customer, matched to their WordPress user. Click one to see their subscriptions and their last 20 payments.
6. Payment Recovery. Every failed payment, how many retries it took, and how much money came back.
7. Connecting Stripe. A restricted key with read access is enough.

== Changelog ==

= 1.3.2 =
* Database queries pass table names and fixed value lists to WordPress as placeholders.
* SadAnalytics' error recording (Settings, Diagnostics) no longer reads PHP's error reporting level. Unless WP_DEBUG is on, it records only the error levels WordPress reports on a production site.
* The bundled Stripe library is updated to 23.1.0.
* The Export button's link to the SadAnalytics Pro page no longer carries the report's search text and filters.

= 1.3.1 =
* The bundled Stripe PHP library is now 23.0.0. Stripe data that SadAnalytics caches during a sync no longer holds a copy of your Stripe key.
* The Freemius opt-in and other Freemius notices for this plugin now show only on the Plugins screen and SadAnalytics' own pages.
* If the server lacks a PHP extension SadAnalytics needs (curl, mbstring or openssl), SadAnalytics now says which one instead of failing later.

= 1.3.0 =
* First public release.

== Upgrade Notice ==

= 1.3.2 =
Database queries pass table names and fixed value lists to WordPress as placeholders, and error recording follows WordPress's own error levels.

= 1.3.1 =
Updates the bundled Stripe library, so data SadAnalytics caches during a sync no longer holds a copy of your Stripe key, and shows its own Freemius notices only on the Plugins screen and SadAnalytics' pages.

= 1.3.0 =
First public release.
