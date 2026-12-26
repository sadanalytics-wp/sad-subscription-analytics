=== Sad Subscription Analytics - MRR, Churn & LTV for Stripe ===
Contributors: sadikb
Tags: stripe, subscriptions, membership, mrr, churn
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See MRR, churn, LTV and cohorts from Stripe payments, right in wp-admin. Only reads from Stripe, and keeps the data on your own site.

== Description ==

Sad Subscription Analytics (SadAnalytics for short) is an analytics plugin for membership and subscription sites that get paid through Stripe. It shows monthly recurring revenue (MRR), churn, customer lifetime value (LTV) and retention inside wp-admin.

https://www.youtube.com/watch?v=gz-CC4N0zWo

There's a [live demo](https://sadanalytics.com/demo/) with the sample numbers of a made-up guitar school. It opens in the browser, with nothing to install.

It connects to Stripe with a [read-only key](https://sadanalytics.com/docs/create-a-restricted-key/) and adds a dashboard, five reports and an optional weekly email with the main numbers. The math happens on your own site, and the data stays in the WordPress database.

SadAnalytics also picks up renewals that Stripe's own MRR misses. WooCommerce Subscriptions, for example, sends each renewal to Stripe as a one-off charge. The plugin spots the pattern and starts counting at the third matching payment.

= Who it's for =

* Membership sites running Paid Memberships Pro, MemberPress or Kadence Memberships (formerly Restrict Content Pro)
* WooCommerce Subscriptions stores on the Stripe gateway
* Courses, communities and SaaS products that run on WordPress and bill through Stripe

WP Simple Pay and recurring Stripe Payment Links work too. The plugin can read any payment that goes through your own Stripe account.

= On the dashboard =

* MRR and ARR (MRR times 12). A yearly plan counts as one twelfth of its price each month.
* Churn, with cancellations and failed payments shown separately
* Changes over any period: cash collected, new customers, cancellations, and MRR gained or lost
* Average lifetime value, and average revenue per paying customer (ARPU)
* 90-day retention, and net revenue retention (the share of MRR kept from existing customers after upgrades, downgrades and cancellations)
* MRR at risk from failed payments
* Renewals due in the next 7, 30 or 90 days, and the cash to expect from the ones in the site's main currency

Compare the main numbers with last month, the same month last year or any earlier month.

= Five reports =

* **Revenue and MRR** shows, month by month, the MRR gained from new, returning and upgrading customers and the MRR lost to downgrades and cancellations. Plan changes are only tracked from the day Stripe is connected.
* **Payment Recovery** lists the invoices where the first payment attempt failed, and how much of that money came in later.
* **Trial Conversions** shows who went from a trial or a free account to paying, and when, with conversion rates at the top.
* **Cohorts** groups customers by the month they first paid, then shows how many are still subscribed after 1, 3, 6 and 12 months.
* **Reactivations** lists everyone who cancelled and later came back.

= Recurring revenue Stripe doesn't count =

Take a $30 monthly box sold through WooCommerce Subscriptions. Stripe gets a $30 charge each month with no subscription behind it, and leaves that customer out of its MRR. The same goes for a plan charged by hand each month.

SadAnalytics looks for these patterns. When a customer has paid the same amount three times at a regular interval, it adds a subscription marked "Detected" and about $30 to MRR. If a guess is wrong, open the customer and mark that subscription as one-time.

Detected subscriptions count in MRR, churn and retention. They won't show up in renewals due, MRR at risk or Payment Recovery, because Stripe has no subscription or invoice for them.

= Customers =

Customers, subscriptions and transactions each have their own list. Open any customer to see their current subscriptions and last 20 payments. If their email in Stripe matches a WordPress user, the two are linked.

Set a target MRR, list test accounts to ignore, and tag where each customer came from. If payments come in more than one currency, add a free exchange-rate key and the plugin converts the rest to the main one.

= Data and privacy =

SadAnalytics reads from Stripe and never changes anything there. There's no SadAnalytics account to create. Nothing gets added to the pages visitors see, and syncing runs in the background. WordPress's own privacy tools can export or erase a customer's personal data. The FAQ lists every outside service the plugin can contact, and when.

= Who made this =

I'm Sadik Bhimani, a WordPress developer. I've been building membership sites for clients since 2011, and this plugin started on one of them: a membership business whose revenue was split between Stripe and bank transfers. The [docs](https://sadanalytics.com/docs/) explain how each number is worked out. If one looks wrong, ask in the support forum. I answer every topic.

= Sad Subscription Analytics Pro =

Sad Subscription Analytics Pro is a separate paid plugin that runs alongside this one. It's for sites where some of the revenue never touches Stripe, or where the numbers have to go into a spreadsheet. Everything described above works without it.

* **CSV export** for the customer, subscription and transaction lists, and for every report except Cohorts.
* **A Paid Memberships Pro connector** for members who pay by check or bank transfer. It skips Stripe orders, because this plugin already has those, and it doesn't import PayPal or other processors.
* **Manual payments.** Enter subscriptions and one-off sales by hand, or load them from a CSV file. This is hidden while the Paid Memberships Pro connector is on, since the same payment could be counted twice.
* **An upcoming payments report** covering every source, overdue payments included. Detected subscriptions aren't in it.
* **Access control.** Pick who can see SadAnalytics and give people who aren't administrators view-only access. Without Sad Subscription Analytics Pro, every administrator can see it.
* **A WooCommerce Subscriptions connector** is planned, with no date yet. It would read subscriptions straight from WooCommerce, so a new subscriber would count from the first payment.

Sad Subscription Analytics Pro, sold through Freemius, comes with email support and a 30-day money-back guarantee. Buy it at [sadanalytics.com/pricing](https://sadanalytics.com/pricing/), then download it and upload it under Plugins, Add Plugin.

== Installation ==

This video shows the whole setup, from installing the plugin to the first look at the dashboard. The narration in both videos is an AI voice.

https://www.youtube.com/watch?v=GHA9J91ZGHc

1. In wp-admin, go to Plugins, Add Plugin, search for "Sad Subscription Analytics", then install and activate it. Or upload the ZIP under Plugins, Add Plugin, Upload Plugin. The [install guide](https://sadanalytics.com/docs/install-and-activate/) has more detail.
2. Choose whether to opt in to update emails, occasional offers and basic usage sharing, or skip. SadAnalytics works the same either way.
3. Open **SadAnalytics** in the admin menu. The setup wizard asks for a Stripe API key. A restricted key with read access is enough, and if the key is missing a permission, the wizard says which one.
4. Start the first sync. It runs in the background, and the dashboard fills in as it goes.

== Frequently Asked Questions ==

= Is SadAnalytics free? =

Yes. Everything in this plugin is free.

= Does it work with WooCommerce Subscriptions? =

Yes, with the Stripe gateway. It doesn't work with WooPayments. WooCommerce sends each renewal to Stripe as a separate charge, so SadAnalytics works out the subscription from the pattern and starts counting it at the third matching payment.

There are limits. These subscriptions count in MRR, churn and retention, but not in renewals due, MRR at risk or Payment Recovery, because Stripe has no subscription or invoice for them. If one stops because a card failed, it counts as a cancellation. Yearly plans take the longest to appear. The first sync goes back 24 months at most, which usually covers only two yearly payments, so most yearly plans show up after their next renewal.

= Does it work with Paid Memberships Pro? =

Yes. Card payments come in from Stripe and are matched to WordPress users by email. If some members pay by check, or by bank transfer outside Stripe, this plugin can't see those payments.

= Does it work with PayPal? =

Not yet. It only reads Stripe, so PayPal payments aren't counted.

= Will it slow down my site? =

No. Nothing is added to the pages visitors see. Syncing runs in the background, in batches, using Action Scheduler. That's the same job queue WooCommerce uses.

= Will my numbers match the Stripe dashboard? =

Not always. SadAnalytics counts the detected subscriptions that Stripe doesn't, and it counts a trial once it's been paid for. It leaves out the test accounts on its ignore list. Other currencies are only converted once an exchange-rate key is added. [This guide](https://sadanalytics.com/docs/numbers-differ-from-stripe/) goes through the differences one by one.

= Which Stripe key do I need? =

A restricted key with read access to customers, subscriptions, charges, invoices and prices. Add products to see plan names. A standard secret key works as well. Either way, the plugin never writes to your Stripe account. Here's a [step-by-step guide](https://sadanalytics.com/docs/create-a-restricted-key/).

= How long does the first sync take? =

Usually 2 to 10 minutes, or longer with a lot of payments. It goes back 24 months by default, with shorter options of 3, 6, 12 or 18 months. Stripe subscriptions that started earlier still count. It's fine to close the wizard while the sync runs.

= Do I need an account? =

No. After activation there's a screen for opting in to update emails, occasional offers and usage sharing. Skip it, and everything works the same.

= Where is my data stored? =

In your own WordPress database. The plugin reads from Stripe and does the calculations on your site. Billing and customer records aren't sent anywhere. The next question lists every outside service SadAnalytics can contact, and when.

= What outside services does SadAnalytics contact? =

SadAnalytics contacts these outside services. It never sends them the billing and customer records it stores.

**Stripe** (your payment provider). SadAnalytics reads your customers, subscriptions, charges, invoices, products and prices from the Stripe API with the key you enter, when you connect or test the key and on every sync. It only reads. [Terms](https://stripe.com/legal/ssa), [Privacy Policy](https://stripe.com/privacy).

**freecurrencyapi.com** (exchange rates). Used only if your site bills in more than one currency and you save a freecurrencyapi.com key in Settings. SadAnalytics sends that key and your main currency code, and gets exchange rates back. It does this when you save the key, and after a sync when no rates are stored yet, the stored rates are a day old, or your main currency has changed. If a request fails, SadAnalytics waits an hour before it tries again, or a day if the key was rejected. [Terms](https://freecurrencyapi.com/terms-of-service/), [Privacy Policy](https://freecurrencyapi.com/privacy-policy/).

**Sentry** (error reports). Off by default. If you turn on error reporting (Settings, Diagnostics), SadAnalytics sends a report when an error happens inside the plugin: the error message, where in the plugin it happened, what the plugin was doing, and the plugin and PHP versions. A report can quote an ID from your payment provider. Email addresses, Stripe secret keys, your Stripe account ID and your server's WordPress and plugin folder paths are removed from its text, and fields named for personal details or secrets are blanked, before it's sent. [Terms](https://sentry.io/terms/), [Privacy Policy](https://sentry.io/privacy/).

**Freemius** (opt-in). On activation SadAnalytics shows an opt-in screen. If you skip it, Freemius receives nothing from this plugin until you opt in later or activate Sad Subscription Analytics Pro with the key from your purchase. That connects this plugin to Freemius under the account you bought it with: Freemius then receives this plugin's version, the Freemius code's version and whether the plugin is active, with your site's web address, title, language and WordPress and PHP versions. If you had not yet answered the opt-in screen, it also receives what an opt-in sends, including the list of your plugins and themes. If you opt in, Freemius receives your site's web address and title, WordPress and PHP versions and language, SadAnalytics' version, the Freemius code's version, whether SadAnalytics is active, your WordPress user's name and email, and, unless you untick it on that screen, the list of your plugins and themes. You can skip it, and SadAnalytics works the same. Once this plugin is connected, you can change what it shares with the Opt Out or Opt In link under Sad Subscription Analytics on the Plugins page, or disconnect the site from your account page, which Settings, Diagnostics links to. [Terms](https://freemius.com/terms/), [Privacy Policy](https://freemius.com/privacy/).

Requests to freecurrencyapi.com and Sentry also carry your site's web address and WordPress version, which WordPress adds by default; requests to Freemius carry your site's web address, which the Freemius code adds.

The SadAnalytics privacy policy: [sadanalytics.com/privacy-policy](https://sadanalytics.com/privacy-policy/).

= Is SadAnalytics a Baremetrics or ChartMogul alternative? =

Yes, for a WordPress site that bills through Stripe. Baremetrics and ChartMogul are hosted services built for SaaS teams. SadAnalytics runs in wp-admin, links customers to their WordPress users and keeps the data on your site. There are side-by-side comparisons with [Baremetrics](https://sadanalytics.com/alternatives/baremetrics/) and [ChartMogul](https://sadanalytics.com/alternatives/chartmogul/).

= Is SadAnalytics made by Stripe? =

No. It's an independent plugin that reads data through Stripe's API. Stripe didn't make it and doesn't endorse or support it.

= Does it work with multisite? =

No. It runs on single WordPress sites and won't activate on a Multisite network.

= Where can I get help? =

In the support forum here on WordPress.org. Every topic gets an answer. There's more at [sadanalytics.com/support](https://sadanalytics.com/support/).

= Where is the source code? =

Each release of SadAnalytics is also published on GitHub: [sadanalytics.com/github](https://sadanalytics.com/github). That repository holds only the released code and does not take issues or pull requests, so please report bugs in the support forum here.

SadAnalytics' own code is not minified. Two bundled libraries ship compiled files, and their readable source is public:

* **Chart.js 4.6.2** (MIT license) draws SadAnalytics' charts. It ships as a minified file with its source map. Source: [github.com/chartjs/Chart.js](https://github.com/chartjs/Chart.js/tree/v4.6.2), tag v4.6.2.
* **The Freemius SDK 2.13.5** runs the opt-in screen, the Opt In / Opt Out link on the Plugins page and, once this plugin is connected, the account page. Its scripts and stylesheets are compiled. Source: [github.com/Freemius/wordpress-sdk](https://github.com/Freemius/wordpress-sdk/tree/2.13.5), tag 2.13.5. Its pricing-page script is built from [github.com/Freemius/pricing-page](https://github.com/Freemius/pricing-page); SadAnalytics' build takes that script's Google Analytics and Gravatar code out.

== Screenshots ==

1. The dashboard, with MRR, subscriptions, customers, lifetime value, MRR at risk and retention. The first three show the change since last month.
2. Changes over a chosen period: cash collected, new customers, cancellations, and where MRR went up or down.
3. The Revenue and MRR report, with each month's new, reactivated, expanded, contracted and churned revenue.
4. The Cohorts report. Of the members who joined each month, how many are still subscribed at 1, 3, 6 and 12 months.
5. The customer list, with one customer open to show their current subscriptions and recent payments. Customers are linked to WordPress users by email.
6. The Payment Recovery report: invoices that needed a retry, how many attempts each one took, and how much money came back.
7. Connecting Stripe. A restricted key with read access is enough.

== Changelog ==

= 1.3.5 =

Some figures can change after this update: past months in the MRR chart and the Revenue report, the Grand total and subtotals under the report tables, new customers, cohort sizes and 90-day retention. SadAnalytics works out the MRR history and the cohorts again in the background, so the Cohorts page can be empty for a short time.

* MRR chart: a subscription that was already paused when SadAnalytics first synced it, or that went unpaid in its first billing period, no longer counts as active in past months. One that is set to cancel later now stays in the chart until it ends. The comparison with last month and net revenue retention follow the same rules. SadAnalytics didn't see an old pause begin, so it estimates the date from the last payment.
* Revenue report: Ending MRR for past months now matches the MRR chart on the Dashboard. The Adjustments column holds what the other columns don't show, such as pauses, so you may see new amounts there.
* Fixed: with "All time" selected, the Revenue report was empty, and the Dashboard showed $0.00 for new and churned MRR and the date Jan 1, 1970.
* Report tables: the Grand total and the subtotals now add up every row that matches your filters. They used to add up only the rows on the page you were looking at.
* New customers and cohorts: someone who subscribed before the imported payments begin no longer shows up as new, or in a cohort, in the month of their first imported payment. Customers whose first charge was recorded just before their subscription started were left out of the cohorts and now count.
* Renewals coming up: paused subscriptions are no longer in the renewals due or in the expected cash.
* Trials: after a scheduled sync, the Dashboard could say that no trial role was selected when one was. It now uses the selected roles, and the line under Trial accounts reads properly.
* WordPress signup rate: it showed 0% right after the first sync, and the next sync corrected it. It is now right from the start.
* WordPress accounts: syncing is faster on many sites with a lot of users, and customers are now linked to their accounts on some older WordPress databases where that never worked.
* Clearer figures: the change in 90-day retention now reads in percentage points, not as a raw number such as "-300". The Customers card and page now say what they count: everyone with a subscription or a payment on record.
* Customer panel: the Tab key now moves through everything in it, the request to check detected subscriptions shows only when one is listed, and the link reads "Open in Stripe".
* Phones: pages no longer slide sideways on a narrow screen. The tabs at the top, the report tables and the cohort heatmap now scroll sideways inside their own area.
* Settings and setup wizard: the Environment switch now shows Live when a live key is connected, and the wizard's target box opens with the saved target. It was empty, and saving it empty cleared the target.
* The request for a review now stays closed after a click on the X. It used to come back on the next page.
* SadAnalytics pages no longer send a sync request when no sync is running.

= 1.3.4 =
* First release on WordPress.org.

== Upgrade Notice ==

= 1.3.5 =
Corrects past months in the MRR chart and the Revenue report, totals under report tables, new customers and cohorts, so some figures can change. The MRR history and the cohorts are worked out again in the background, and the Cohorts page can be empty for a short time.

= 1.3.4 =
First release on WordPress.org.
