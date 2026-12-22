# 🖥️ WHMCS OVHcloud reseller module

![Version](https://img.shields.io/badge/version-1.2.0-089bd6)
![WHMCS](https://img.shields.io/badge/WHMCS-9.0.x-1c4587)
![PHP](https://img.shields.io/badge/PHP-8.2%20%7C%208.3-777bb4)
![OVHcloud](https://img.shields.io/badge/OVHcloud-VPS%20API%20v6-123f6d)
![License](https://img.shields.io/badge/license-Source--Available%20(No%20Resale)-2ea44f)

Resell **OVHcloud VPS** straight from WHMCS: one product where the customer picks the OS
image (free Linux distros, the **[Docker](https://www.docker.com/)** and
**[n8n](https://n8n.io/)** app images, and optionally paid Windows), with automatic
ordering on your own OVH account, a full self-service control panel in the client area,
billing that matches the OVH commitment term, and automatic cancellation. cPanel and
Plesk images are never offered (their licenses would be billed to you).

> **TL;DR** A customer orders a VPS in your WHMCS store → the module places the order on
> *your* OVH account, pays it automatically, resolves the delivered VPS, and hands the
> customer a control panel (power, console, reinstall, snapshots, backups, network, ...).
> If the installed image is n8n, an extra **n8n** tab appears on top of the normal ones.
> You keep the margin between your WHMCS price and your OVH cost.

---

## 📑 Table of contents

1. [What's new in 1.2.0](#-whats-new-in-120)
2. [What it does / does not do](#-what-it-does)
3. [How the code is organised](#-how-the-code-is-organised)
4. [Requirements](#-requirements)
5. [Installation (cPanel, no SSH)](#-installation-cpanel-no-ssh)
6. [OVH API credentials](#-ovh-api-credentials)
7. [Configure the server in WHMCS](#-configure-the-server-in-whmcs)
8. [Create and configure a product](#-create-and-configure-a-product)
9. [Plan codes](#-plan-codes)
10. [Billing: WHMCS cycle to OVH commitment](#-billing-whmcs-cycle-to-ovh-commitment)
11. [Stock / availability](#-stock--availability)
12. [How it works (lifecycle)](#-how-it-works-lifecycle)
13. [OS images (Docker, n8n, Windows)](#-os-images-docker-n8n-windows)
14. [Useful commands](#-useful-commands)
15. [Testing](#-testing)
16. [Localization note](#-localization-note)
17. [Security notes](#-security-notes)
18. [Roadmap](#-roadmap)
19. [Disclaimer & trademarks](#-disclaimer--trademarks)
20. [License](#-license)

---

## 🆕 What's new in 1.2.0

- **WHMCS 9 login fixed.** The encrypted Access Hash is read correctly, and a missing key is
  reported clearly instead of OVH's *"You must login first"*.
- **Renew Only When Paid** (new product setting, off by default). OVH auto-renew stays off
  and the module buys each OVH renewal after the customer pays it in WHMCS, so a customer
  who leaves after one month no longer costs you part of the next one. **Needs three more
  rights on the OVH key** - see [Renew Only When Paid](#renew-only-when-paid).
- **No double purchases.** A checkout that gets no answer from OVH is checked before
  anything is ordered again.
- **Safer Generate OVH options.** Every change is listed, with prices and services
  affected, and nothing is written until you confirm.
- **2027 range disks.** The mandatory base disk (*Storage*) is now separate from the
  additional disks (*Disk*); picking an extra disk used to drop the base one. Click
  *Generate OVH options* on each 2027 product and review the prices of both lists.
- **Suspended customers** can no longer operate the VPS from the client area.
- OVH API: model upgrades, termination and console follow the current API schema.

---

## 🆕 What's new in 1.1.0

Released 2026-07-17. Highlights since 1.0.0:

- **Instant Reinstall OS list.** The image list on the Reinstall tab is served from a
  cache the cron keeps permanently warm (pre-warmed on delivery, refreshed before it
  expires, dropped on termination), so it loads instantly instead of waiting on dozens
  of sequential OVH calls. The tab also gained a loading indicator and a retry button.
- **Paid options gate their tabs.** Snapshot is a paid OVH option with no free tier, so
  the client *Snapshots* tab unlocks only when the service was bought with that option;
  otherwise it shows an "Add this option" button that jumps to the service's
  configure-options page.
- **Backups tab focused on what is sold.** The free Automated Backup (Standard) panel
  now includes **point-in-time restore** (pick a restore point, one click); the unsold
  Veeam and Backup-FTP panels were removed.
- **Storage upsell.** The Storage tab totals the system disk + additional disks and
  offers an "Add storage" button straight to the configure-options page.
- **Snapshot UX.** Creating a snapshot polls until it lands (the panel refreshes
  itself), and Revert/Delete stay disabled while no snapshot exists.
- **Cancellation hardening.** Customer cancellations and admin terminations pause OVH
  auto-renewal (no email token needed); the admin panel gained pause/resume
  auto-renew buttons. Suspending an unpaid service also pauses its renewal.
- **Windows delivered manually**, **Docker/n8n access emails**, **Portuguese email
  templates**, and the **catalog watchdog** with a margin recap - detailed in the
  sections below.

---

## ✨ What it does

### ✅ Capabilities

| Area | What you get |
|---|---|
| **Automatic provisioning** | Orders the VPS through the OVH order cart, pays it with the account's preferred payment method (`autoPay`), and resolves the delivered `serviceName`. Idempotent: a service that already has an order is never re-ordered (no double billing). |
| **Asynchronous delivery** | If OVH has not finished building the VPS at checkout time, the WHMCS cron finishes the job and maps the new VPS to the service. |
| **Catalog sync** | Pulls the public OVH VPS catalog (plans, datacenters, OS images, add-ons) into local cache tables for the configuration UI. |
| **One-click configurable options** | Generates the WHMCS *Configurable Options* (Operating System, Datacenter, and paid extras) for a product directly from the OVH catalog - no need to create a service first. The OS dropdown offers every catalog image except the cPanel/Plesk families (never sold). Re-running the generation SYNCS the options: existing prices are kept, new options start at 0, removed ones are deleted. |
| **Billing term matching** | Picks the OVH commitment that matches the customer's WHMCS billing cycle, capturing the deepest discount **without ever committing you on OVH for longer than the customer paid**. Multi-year terms re-commit automatically. |
| **Live stock control** | Hourly check of OVH stock per plan and per datacenter, driving WHMCS native stock control. Out-of-stock datacenters render as disabled options in the cart. |
| **Catalog watchdog** | Daily diff of the live OVH catalog against the synced copy, for the plans you sell: plan withdrawn, OS images added/retired, addons changed, any price change. One admin email per upstream change, with a WHMCS-price vs OVH-price margin recap, so you re-check your margins before accepting the new catalog. |
| **Suspend / unsuspend** | Maps to OVH `stop` / `start`. |
| **Automatic cancellation** | On a cancellation request the module pauses OVH auto-renewal (`renew.automatic=false`, no email token) so OVH stops billing you; the VPS keeps running until the paid term ends and then lapses (OVH deletes it after its grace period). The admin *Pause Renewal* button drives the same flow end to end: it pauses OVH auto-renewal AND registers a WHMCS cancellation request (End of Billing Period), so WHMCS cancels the service and stops invoicing at the due date instead of leaving it Active forever; *Resume Auto-Renew* undoes both. |
| **Option & model upgrades** | When a customer buys an extra (backup, snapshot, additional disk, IP, Veeam) mid-term, the module orders it on the existing VPS (`cartServiceOption`). It also upgrades the VPS to a bigger model in place (`ChangePackage` to a larger plan, via OVH `order/upgrade`). Both are add-only, auto-paid, and gated (orderability/OVH upgrade offers + a dry-run before every charge). When the in-place model upgrade settles, the customer gets the **"OVH VPS Upgrade Complete"** email with the new specs. |
| **Customer control panel** | Power, VNC console, OS reinstall (image list served instantly from a cron-warmed cache, with a loading/retry state), snapshots (paid OVH option: the tab unlocks when the service includes it, otherwise it shows an upgrade button), automated backups with point-in-time restore (the mandatory Standard tier ships with every service; a paid OVH option since the 2027 range), additional disks with an "Add storage" upsell, IPs + reverse DNS, secondary DNS. Every service gets the full panel; Linux images (Docker and n8n included) also get the automated access bootstrap and access email. |
| **n8n tab** | When the installed OS is an n8n image, the client area shows an **n8n** tab with the editor URL (port 5678 by default) IN ADDITION to all the normal tabs. |
| **Admin service panel** | All client actions plus admin-only controls: sync catalog, generate options, retry provisioning, set `serviceName` manually, confirm immediate termination, pause/resume auto-renew (kept in sync with a WHMCS cancellation request), and view OVH cost (your margin). |
| **Audit trail** | Every OVH API call and order step is logged to the WHMCS module log and to the module's own task-log table. Each order records the OVH dry-run cost for margin auditing. |

### ❌ What it does NOT do (and why)

| Limitation | Why |
|---|---|
| **No option removal / downgrade** via `ChangePackage` | OVH options are cancelled separately from the order flow; the OVH API does not expose an in-cart removal, so the module is **add-only** and refuses removals/reductions with a clear message rather than silently desyncing WHMCS from OVH. |
| **No model downgrade** (e.g. VPS-3 → VPS-1) | OVH does not support shrinking a VPS in place; it requires a brand-new VPS plus a manual migration. The module refuses any target that is not in the upgrade offers OVH lists for the VPS. |
| **Immediate hard-termination needs a token** | OVH emails a confirmation token to the account holder for an instant `POST /terminate`. The automatic path (pause auto-renew) needs no token; for immediate deletion, click Terminate then paste the token into *Confirm Termination* on the admin panel. |
| **Usage graphs are best-effort** | OVH deprecated `/use` and `/monitoring`; the module reads `/statistics`, whose exact contract varies by VPS generation. |
| **First order on a brand-new OVH account may 403** | OVH may require a manual anti-fraud review on the first order of a new account. Validate with one test order before going live. |
| **You can only sell what your OVH account can order now** | The module orders on *your* account, so stock and orderability mirror your account. It surfaces this honestly via stock control instead of failing at checkout. |

---

## 🗂️ How the code is organised

The module follows the standard WHMCS server-module layout. The WHMCS entry points are
thin wrappers; all logic lives in small single-responsibility classes under `lib/`
(PSR-4 namespace `OvhVps\`). The "pure" classes (`Term`, `Catalog::parse`,
`ConfigOptions::map`, `Upgrade::detectChange`) have no WHMCS/HTTP dependency and are
unit-tested offline.

```text
ovhvps/
├── ovhvps.php            # WHMCS module entry points (ovhvps_CreateAccount, _ClientArea, ...)
├── hooks.php             # WHMCS hooks: cancellation, cron, cart/admin asset injection
├── ajax.php              # Secure AJAX endpoint (CSRF + ownership) for panel actions
├── lib/
│   ├── bootstrap.php     # Composer autoload + PSR-4 fallback for OvhVps\
│   ├── Helper.php        # Config fields, OVH client factory, logging, params rebuild
│   ├── OvhClient.php     # Thin wrapper over the OVH SDK with normalised errors
│   ├── OvhApiException.php
│   ├── Provisioning.php  # The full order-cart → checkout → resolve serviceName flow
│   ├── Lifecycle.php     # suspend/unsuspend/terminate, stop/resume auto-renew
│   ├── Renewal.php       # Renew Only When Paid: buys OVH renewals after payment
│   ├── Catalog.php       # Sync + read the OVH public VPS catalog into cache tables
│   ├── Availability.php  # OVH stock → WHMCS native stock control (hourly)
│   ├── ConfigOptions.php # Generate WHMCS configurable options + map selections to OVH
│   ├── Term.php          # WHMCS billing cycle → OVH (duration, pricingMode)
│   ├── Upgrade.php        # ChangePackage: add paid options to an existing VPS
│   ├── Actions.php       # Client+admin VPS actions (power, console, snapshots, ...)
│   ├── Images.php        # Reinstall-image catalogue cache (kept warm by the cron)
│   ├── AdminActions.php  # Admin-only actions (sync, generate, retry, confirm, ...)
│   ├── Cron.php          # Background reconciliation of pending provisioning
│   └── Database.php      # Schema + data access for the module's mod_ovhvps_* tables
├── assets/js/            # Client panel, admin panel, product panel, cart stock script
├── templates/            # Smarty templates for the client area (overview, error)
├── lang/                 # Client-area strings (english.php, portuguese-pt.php)
├── tests/                # Offline unit tests (pure logic, no WHMCS/network)
└── vendor/               # Composer dependencies (OVH SDK). Not committed; see below.
```

> 💡 New to the code? Start at `ovhvps.php` (the WHMCS contract), then read
> `lib/Provisioning.php` (the order flow) and `lib/Lifecycle.php` (cancellation).
> Every class carries a header docblock explaining its responsibility.

---

## 📋 Requirements

- **WHMCS 9.0.x.** The WHMCS site must run on **PHP 8.2 or 8.3** - 9.0 does **not**
  support 8.4. (A newer PHP, e.g. Herd's 8.4, is fine for local dev/Composer, just not the live site.)
- **ionCube Loader ≥ 13.0.2** (14.4 recommended) - required by WHMCS itself.
- An **OVHcloud account** with a **default payment method** set (autoPay needs it).
- The **WHMCS cron** running (the module finishes async provisioning and refreshes stock
  on the `AfterCronJob` hook).

---

## 📦 Installation (cPanel, no SSH)

**You do not need SSH or to run Composer on the server.** The dependencies
(`vendor/`, the OVH SDK) ship inside the release package.

1. **cPanel → File Manager**, open your WHMCS folder → **`modules/servers/`**.
2. **Upload** the module zip (the one that includes the `vendor/` folder) and **Extract**
   it here. The result must be exactly `modules/servers/ovhvps/`, with `ovhvps.php` and the
   `vendor/` folder side by side (no `ovhvps/ovhvps` nesting).
3. Confirm that **`modules/servers/ovhvps/vendor/autoload.php`** exists.
4. Make sure the **WHMCS cron** is active (cPanel → Cron Jobs; if WHMCS already works, the
   cron is already there).

> ⚠️ The error **"OVH SDK not found. Run composer install"** means `vendor/autoload.php` is
> missing at that path (incomplete/corrupted zip, or wrong nesting) - **not** that you need
> to run Composer on the server. Re-upload the package with `vendor/` intact.

To rebuild `vendor/` on a dev machine, see [Useful commands](#-useful-commands).

> 🧩 **Cloning from GitHub?** This repository does **not** track `vendor/`. After cloning,
> run `composer install --no-dev` to fetch the OVH SDK before zipping/deploying.

---

## 🔑 OVH API credentials

Create a token at **https://api.ovh.com/createToken/** (or your region's `eu.` / `ca.` /
`us.` console) with these access rules:

```text
GET    /me*
GET    /vps*
POST   /vps*
PUT    /vps*
DELETE /vps*
GET    /order*
POST   /order*
GET    /service/*            # Renew Only When Paid
POST   /service/*            # Renew Only When Paid
POST   /me/order/*           # Renew Only When Paid: pays the renewal order
GET    /auth/currentCredential
GET    /services*
PUT    /services*
```

You receive three values: **Application Key**, **Application Secret**, and **Consumer Key**.

---

## 🖧 Configure the server in WHMCS

The API keys go on the **Server** configuration (not on the product):
`Configuration → System Settings → Servers → Add New Server`, module
**OVHcloud VPS**. WHMCS shows generic fields - the module reuses them like this:

| WHMCS field | What to put there |
|---|---|
| **Hostname** | the endpoint: `ovh-eu`, `ovh-ca` or `ovh-us` *(not a real IP/host)* |
| **Username** | Application Key |
| **Password** | Application Secret |
| **Access Hash** | Consumer Key |
| IP Address | *(leave empty)* |

Click **Test Connection** → it should report `Connected to OVH account <nichandle>`.
Then put this server in a **Server Group** and link your products to that group.

> If the Hostname is empty or invalid, the module defaults to `ovh-eu`.

> ⚠️ **After updating to WHMCS 9**: WHMCS now stores the Access Hash encrypted. The module
> reads both forms, but if Test Connection says *"OVH Consumer Key missing or unreadable"*
> (older module versions showed OVH's own *"You must login first"*), paste the Consumer Key
> into **Access Hash** again, save the server and re-test.

---

## 🛠️ Create and configure a product

1. Create a product using the **OVHcloud VPS** module and link it to the
   **Server Group** that holds the server with the credentials.
2. On the **Module Settings** tab:

   | Field | Value / example |
   |---|---|
   | **OVH Subsidiary** | `PT` (the default; must match the account country) |
   | **VPS Plan Code** | from the [plan table](#-plan-codes), e.g. `vps-2027-model1` |
   | **Billing Duration** | `P1M` *(fallback - see [Billing](#-billing-whmcs-cycle-to-ovh-commitment))* |
   | **Pricing Mode** | `default` *(fallback)* |
   | **Default OS** | e.g. `Debian 12` (fallback only, used if the customer does not pick one; use a plain free Linux image) |
   | **Default Datacenter** | e.g. `GRA` (**required** - the plan's only mandatory config) |
   | **Auto Delete On Terminate** | on (automatic cancellation at end of term) |
   | **Request Immediate Termination** | off (only enable for token-based instant termination) |
   | **Renew Only When Paid** | see [Renew Only When Paid](#renew-only-when-paid) before enabling |

3. **Save** the product.
4. At the bottom of the product edit page a panel appears: **"OVH VPS - configurable
   options"** (the script relocates it into the *Module Settings* tab). Click **Generate
   OVH options** → it syncs the catalog and automatically creates the *Configurable
   Options* (Operating System, Datacenter, and extras) for this product. **You do not need
   to create a service first.**
5. New options are created at **price 0**: OS and Datacenter stay free (normal, except a
   Windows markup if you sell Windows); set the **price of the extras** (Backup, Snapshot,
   Disk, IP, Veeam) in the WHMCS native *Configurable Options* editor. Out-of-stock
   datacenters become unavailable automatically (see [Stock](#-stock--availability)).
   Note: **Snapshot** is a paid OVH option with no free tier - buying it is also what
   unlocks the client-area *Snapshots* tab. Since the 2027 range the Automated Backup
   **Standard** tier is a paid, **mandatory** OVH option (the family has no "None"
   value, so every order includes at least Standard) - price it above your OVH cost.
6. Clicking **Generate OVH options** again **syncs** the options with the catalog:
   existing options **keep their prices**, new catalog entries are added at price 0, and
   options no longer offered (e.g. an image OVH retired, or the excluded cPanel/Plesk
   families) are removed. When options already exist, the module first **lists every
   change** (including which removed options have a price or are used by services) and
   writes nothing until you confirm. An option OVH renames keeps its price; one you
   renamed by hand in WHMCS cannot be matched, so it is listed as removed + added.

> The same set of actions also exists on the admin **service** panel
> (*OVH VPS Management*): Sync Catalog, Generate Config Options, Check Stock, Retry
> Provisioning, Refresh Info, etc.

---

## 🧾 Plan codes

One product = one plan. Codes for the current range (subsidiary PT) - write into the
**VPS Plan Code** field:

| planCode            | Product (invoice name) | Notes |
|---------------------|------------------------|-------|
| `vps-2027-model1`   | VPS-1 2027             | no Windows option on this model |
| `vps-2027-model2`   | VPS-2 2027             | |
| `vps-2027-model3`   | VPS-3 2027             | |
| `vps-2027-model4`   | VPS-4 2027             | |

The previous range (`vps-2025-model1..6`, invoiced as "VPS-x 2026") is still in the
catalog and keeps serving existing services; new products should use the 2027 codes
above. The numbering shifts between ranges (VPS-4 2027 has the specs of the old
VPS-3 2026) - compare specs, not invoice names. **Do not use** the `.LZ` local-zone
variants, the `-degressivity*` / `-10percent` variants, or older ranges
(`vps-value-*`, `vps-essential-*`, ...). To inspect your account's catalog (public, no
auth required):

```text
GET https://eu.api.ovh.com/1.0/order/catalog/public/vps?ovhSubsidiary=PT
```

---

## 💰 Billing: WHMCS cycle to OVH commitment

The module orders on OVH the **term that matches the billing cycle the customer chose** -
capturing the best discount **without ever committing you on OVH for longer than the
customer paid you for**.

| WHMCS cycle    | OVH order          | Commitment |
|----------------|--------------------|------------|
| Monthly        | `P1M` / `default`   | none |
| Quarterly      | `P1M` / `default`   | none* |
| Semi-Annually  | `P6M` / `upfront6`  | 6 months |
| Annually       | `P12M` / `upfront12`| 12 months |
| Biennially     | `P12M` / `upfront12`| 12 months → re-commits in year 2 |
| Triennially    | `P12M` / `upfront12`| 12 months → re-commits in years 2 and 3 |

\* OVH has no 3-month mode; quarterly falls back to monthly so you never commit longer
than the customer paid.

- Multi-year works because the OVH commitment **re-commits itself** every 12 months
  (`REACTIVATE_ENGAGEMENT`), always at the best price. The module sets
  `renew.automatic = true` after the order so this happens (with *Renew Only When Paid*,
  only until the last 60 days of the term).
- **Requirement:** a synced catalog (click *Generate OVH options* or *Sync Catalog*).
- **Fallback:** without a synced catalog, or for an unknown cycle, it uses the product's
  **Billing Duration** / **Pricing Mode** fields (so the safe default is `P1M` / `default`).
- The price you charge the customer is set on the product's **Pricing** tab (monthly,
  annual, ...) - the module only handles the term ordered on OVH.

### Renew Only When Paid

With auto-renew on, OVH realigns the service to the 1st of the month and charges you before
the customer's next invoice is due (and, per OVH's terms, it must be switched off before the
19th to avoid the next charge). With this setting on, the module keeps auto-renew **off** and
compares the OVH expiry with the WHMCS **Next Due Date**, i.e. what the customer has paid for:

| Situation | What the module does |
|---|---|
| Customer paid beyond the OVH expiry | orders and pays the renewal in the last 7 days (never more months than were paid) |
| Not paid, 5 days and 1 day before expiry | emails the customer (*OVH VPS Renewal Due*) and the admins; buys nothing |
| Not paid at expiry | **OVH suspends the VPS and deletes it a few days later** |
| Cancelled at the end of the period | keeps the VPS until the paid period ends |
| Paid, but the renewal keeps failing | retries hourly, emails you, and 2 days before expiry switches OVH auto-renew back on |
| Annual term | left alone until its last 60 days |

To enable it:

1. Create a new OVH key with **all** the rights listed in [OVH API credentials](#-ovh-api-credentials) and
   put it on the server. The OVH account needs a valid default payment method.
2. On an inexpensive VPS, open the service in the WHMCS admin and click **Check Renewal**: it
   lists missing rights and OVH's own dry-run price, and buys nothing.
3. Click **Renew Now** (it asks first): this buys one real month. Confirm in the OVH Manager
   that the order was paid and the expiry moved by one month.
4. Tick **Renew Only When Paid** on the product. It applies to all of its services, existing
   ones included.

Keep the WHMCS invoice generation several days ahead of the due date, so customers can pay in
time. Customers who pay on the due date itself may find the VPS already suspended until the
renewal is processed.

---

## 📦 Stock / availability

Because the module orders on **your** OVH account, you can only sell what the account can
order right now. The module keeps WHMCS in sync:

- **Plan level:** the cron checks `GET /vps/order/rule/datacenter` per product (hourly) and
  drives **WHMCS native stock control**: out of stock → `qty=0` (shows *Out of Stock*, the
  product stays visible); back in stock → `qty=999`.
- **Datacenter level:** out-of-stock datacenters are marked on the *Datacenter* option and
  `assets/js/ovhvps.stock.js` (injected on the cart) **disables them** - they stay
  **visible but not selectable**.
- **Provisioning guards:** it never orders a plan *or* a datacenter marked unavailable
  (on top of the checkout dry-run that prevents charging blindly).
- **Catalog watchdog:** once a day the module also diffs the **live** OVH catalog against
  the synced copy for the plans you sell. If OVH withdrew a plan, added/retired an OS
  image, changed an addon, or changed any price, the WHMCS admins get ONE email
  summarising the changes plus a margin recap (your WHMCS monthly price vs the current
  OVH monthly price per product). The store keeps selling from the synced copy until you
  accept the changes with **Sync Catalog** + **Generate OVH options**; the alert repeats
  only when OVH changes something else.
- Force a check from the admin service panel → **Check Stock** (stock) or
  **Check Catalog Changes** (watchdog).

> The module **manages** stock for ovhvps products - do not set the quantity by hand.

💡 Tip: sell the tiers the account can order today; list the rest as *"contact us"* products
(without this module).

---

## ♻️ How it works (lifecycle)

- **Order** (`CreateAccount`): `POST /order/cart` → assign → add `/vps` → read
  `requiredConfiguration` → set config (one label per call) → add options → `GET checkout`
  (dry-run, records your cost) → `POST checkout` with `autoPayWithPreferredPaymentMethod`.
  The `serviceName` is resolved by polling `/vps`; if OVH is slow, the cron finishes it.
- **Suspend / unsuspend**: `stop` / `start`.
- **Cancellation** (`TerminateAccount` + the `CancellationRequest` hook): pauses OVH
  auto-renewal (`renew.automatic=false`) so OVH stops billing you; the VPS lapses at the end
  of the paid term. Runs for both customer cancellations and admin terminations.
  The admin *Pause Renewal* button additionally registers a WHMCS cancellation request
  (End of Billing Period) so WHMCS itself cancels the service and stops invoicing at the
  due date; *Resume Auto-Renew* removes that request again. Without the request, a paused
  service would stay Active in WHMCS (and keep invoicing) after OVH expires the VPS.
- **Auto-renew**: guaranteed after delivery (synchronous path and via cron) so multi-year
  terms survive past the first engagement.
- **Upgrades** (`ChangePackage`): when the customer buys an extra (backup, snapshot,
  additional disk, IP, Veeam) mid-term, the module orders it on the existing VPS
  (`cartServiceOption`); it also upgrades the VPS to a bigger model in place via OVH
  `order/upgrade`. Both are *add-only*, auto-paid, and gated (orderability/OVH upgrade offers
  + dry-run); the model resize reboots the VPS, the cron refreshes the model afterwards
  and emails the customer the **"OVH VPS Upgrade Complete"** summary.
  Removals and downgrades are refused with a message.
- **Client area**: power, VNC console, OS reinstall (instant image list from the
  cron-warmed cache), snapshots (tab locked behind the paid Snapshot option, with an
  upgrade button when missing), automated backups with point-in-time restore, disks +
  "Add storage" upsell, IPs + reverse DNS, secondary DNS - the full panel for every
  service, plus an **n8n** tab shown automatically (in addition to the normal tabs)
  when the installed OS is an n8n image.
- **Admin service panel**: every client action + sync catalog, generate options, retry
  provisioning, set `serviceName`, confirm termination, pause/resume renewal (synced with
  a WHMCS cancellation request), and cost/margin info.

---

## 🤖 OS images (Docker, n8n, Windows)

OVH delivers applications like n8n and Docker as **"distribution + application" OS images**,
not as separate plans - they show up as OS values in the catalog (e.g. `Debian 12 - n8n`).
There is **one product and one sale path**: after *Generate OVH options* the **Operating
System** dropdown lists the plan's catalog images and the customer picks one. Because the
choice comes from the OS option, the module attaches the matching OVH license addon (free
Linux, paid Windows) automatically, so the cart is always complete and the license can never
be mismatched.

The **Docker and n8n images are included in the OS choices of every installation, at no
extra cost, because of how they are licensed**: Docker Engine is open source and n8n is
fair-code (free to self-host), so OVH ships them as free image variants - there is no
license fee for you or your customer, and any Linux service can reinstall into or out of
them freely. License-fee images work differently: Windows attaches a **paid OVH license**
(you set the markup), and cPanel/Plesk are **never offered** because their licenses would
be billed to you.

Image policy, enforced server-side at generation AND at reinstall:

| Family | Sold? | Reinstall? |
|---|---|---|
| Plain Linux distros (Debian, Ubuntu, ...) | ✅ free | ✅ any Linux service |
| App images (**Docker**, **n8n**) | ✅ free | ✅ any Linux service (in and out, freely) |
| **Windows** | ✅ paid OVH license attached; set your markup as the price of the Windows sub-options | 🔒 locked both ways: only a service ordered with Windows may reinstall Windows, and a Windows service may ONLY reinstall Windows (its license keeps billing either way) |
| **cPanel / Plesk** | ❌ never (their licenses would be billed to you) | ❌ never |

**n8n is just an image.** The module decides a service is n8n purely from its **installed OS
name containing "n8n"** (refreshed on every reinstall) - there is no separate n8n product or
flag. Every service gets the **full client panel** (Console, Reinstall OS, Network, root
access, password change, ...); when the installed image is n8n, an extra **n8n** tab appears
with the editor URL (port 5678 by default). Reinstall to a plain distro and the tab
disappears; reinstall to n8n and it comes back.

**Emails.** All customer templates are **module-managed** (created and updated
automatically, no manual template setup): an English base plus a Portuguese variant
registered for both the `portuguese` and `portuguese-pt` client languages (any other
language falls back to English). Passwords are injected at send time and never stored.

| Template | When it is sent |
|---|---|
| **OVH VPS Access Ready** | Every delivered or reinstalled **Linux** VPS, after the SSH access bootstrap. Login is the image's default sudo user (e.g. `debian`) with the generated password; the same password is also set for `root` (reachable via the KVM console). |
| **OVH n8n Access Ready** | IN ADDITION, when the installed image is n8n: the editor URL. The owner account is created on the first browser visit; reinstalling resets it. |
| **OVH Docker Ready** | IN ADDITION, when the installed image is Docker: the Docker quick-start. |
| **OVH VPS Windows Ready** | Windows delivery heads-up, credential-free (see the note below). |
| **OVH VPS Password Changed** | Confirmation after the customer changes the VPS password from the panel (no password echoed). |
| **OVH VPS Upgrade Complete** | When an in-place model upgrade finishes (the VPS is back to running): includes the new product's specs. |

The app emails follow the INSTALLED image, so every reinstall into (or out of) an app image
re-sends exactly the emails that match the new installation. The reseller side gets **admin
emails** that need no template setup: the daily **catalog watchdog** digest (upstream
plan/image/price changes + margin recap) and the **manual Windows delivery** notice.

> ⚠️ **Windows is delivered manually.** There is no SSH bootstrap on Windows and the module
> never rebuilds a delivered Windows VPS (that would wipe the OVH-installed licensed Windows).
> Instead, once OVH reports the IPv4 the cron mirrors it into the service, parks it at
> `access_state = 'manual'`, sends the customer the credential-free **"OVH VPS Windows Ready"**
> email, and emails the WHMCS admins to deliver the login by hand: OVH sends the Windows
> administrator password to the **OVH account owner** (also visible in the OVH Manager), never
> to your customer. The client panel (power, console, network, ...) works as usual.

### Upgrading from the split VPS/VPS-n8n model

Earlier versions sold n8n as a separate trimmed-down product. To migrate a deployed WHMCS:

1. Upload/extract the new module zip over `modules/servers/ovhvps/` (plain overwrite).
2. Delete the dedicated n8n product(s) and their generated *Configurable Options* group.
3. On each remaining VPS product, click **Generate OVH options** once - the sync adds the
   n8n/Docker images, removes cPanel/Plesk, and **keeps your configured prices**.
4. Old n8n test services sit at `access_state = 'web'` (no root access). Either terminate
   them, or force the bootstrap with
   `UPDATE mod_ovhvps_servers SET access_state = 'none' WHERE access_state = 'web';`
   (**destructive**: the bootstrap rebuilds the VPS).
5. Email templates update automatically on the next request (template revision bump).

---

## 🧰 Useful commands

**On the server (cPanel):** you do not run shell commands. The only "command" is the
**WHMCS cron**, configured in *cPanel → Cron Jobs* (you should already have it for WHMCS).
To force it by hand (if you have access): `php -q <whmcs>/crons/cron.php`.

**On the development machine (PHP/Composer):**

```bash
# Offline unit tests (pure logic, no WHMCS/network):
php -n tests/term_test.php          # expects "ALL TESTS PASSED"
php -n tests/upgrade_test.php
# more suites live in tests/ (access, configoptions, catalog, watchdog, ...)

# Lint a single file:
php -n -l lib/Term.php

# Rebuild dependencies (generates the vendor/ folder for packaging):
composer install --no-dev
```

> **Herd note (Windows):** Herd's PHP 8.4 has a broken `auto_prepend_file` and missing
> extension warnings. Therefore:
> - tests/lint use **`php -n`** (ignores php.ini).
> - for Composer, use: `php -d auto_prepend_file='' <path>/composer.phar install --no-dev`.

After rebuilding `vendor/`, package the `ovhvps/` folder **with** `vendor/` and follow the
[Installation](#-installation-cpanel-no-ssh) steps.

---

## 🧪 Testing

- **Offline unit tests** cover the pure logic (billing-term mapping, option diffing,
  image family/reinstall policy, access bootstrap rules, catalog parsing, watchdog
  diffing). Run `php -n tests/term_test.php` and `php -n tests/upgrade_test.php`
  (expect `ALL TESTS PASSED`); the other suites under `tests/` run the same way.
- **Live validation:** the WHMCS/OVH paths can only be fully confirmed against a real
  account. Place one real order with the cheapest plan you can order, then watch
  *Utilities -> Logs -> Module Log* (filter `ovhvps`) to confirm order acceptance,
  `serviceName` resolution, the client-area actions, and automatic cancellation.

---

## 🌍 Localization note

The client area is translatable via `lang/` (`english.php`, `portuguese-pt.php`); WHMCS
loads the file matching the client's language and falls back to English.

Some storefront strings are **not** in the language files, because they are baked into the
generated Configurable Options (whose option names are static text, not run through `$LANG`).
The out-of-stock marker appended to datacenter options defaults to Portuguese
(`" - Fora de Stock"`). If you want a different language, change it in two places (they must
match):

- `lib/ConfigOptions.php` → `OOS_MARKER`
- `assets/js/ovhvps.stock.js` → `MARKER`

The Datacenter options also show friendly **"City, Country"** names in English (e.g.
`Warsaw, Poland` instead of `WAW`); the OVH code is still what gets ordered, only the visible
label changes. Edit or extend the mapping in `lib/Datacenters.php` → `NAMES` (an unmapped code
falls back to its raw code). Re-run "Generate OVH options" after changing it.

---

## 🔒 Security notes

- **No secrets in the repo.** OVH credentials live in the WHMCS Server configuration
  (encrypted by WHMCS) and are read at runtime - never hard-coded.
- **AJAX endpoint** (`ajax.php`) bootstraps WHMCS, enforces a per-session CSRF token, and
  verifies the logged-in client owns the service (admins bypass ownership). Admin-only
  actions require an authenticated admin.
- **Idempotent ordering** prevents double charges: a service that already has an OVH order
  is never re-ordered, and a dry-run runs before every real checkout.
- Output rendered in admin panels is HTML-escaped.

---

## 🗺️ Roadmap

- **Auto-wiring of WHMCS "Package Upgrades"**: option and in-place model upgrades
  (`ChangePackage`) are built and gated (orderability/OVH upgrade offers + dry-run); what
  remains is auto-configuring the product's *Package Upgrades* from the catalog (it writes
  WHMCS core tables, so it needs a WHMCS schema check first). For now, enable those manually.

---

## ⚖️ Disclaimer & trademarks

This is an **independent, unofficial** module. It is **not affiliated with, endorsed by, or
sponsored by OVHcloud or WHMCS**. "OVHcloud", "WHMCS", and "n8n" are trademarks of their
respective owners and are used here only to describe interoperability.

The module orders real, paid services on **your own** OVH account. You are responsible for
your OVH costs, your customer pricing, and compliance with the OVH and WHMCS terms of
service. The software is provided "as is", without warranty of any kind.

---

## 📄 License

**Source-available, no-resale.** See [`LICENSE`](LICENSE) for the exact terms.

- ✅ You may **use, self-host, and modify** this module, including to run your own
  hosting/reseller business.
- ❌ You may **not sell, resell, sublicense, or redistribute** the module (or a modified
  version) as a paid product, service, or download.

Commercial distribution rights are reserved by the copyright holder.

> This is **not** an OSI-approved open-source license. If you need airtight commercial
> protection, have it reviewed by a lawyer.
