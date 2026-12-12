# PeakURL Community Edition

[![CI Quality Gate](https://github.com/PeakURL/PeakURL/actions/workflows/ci.yml/badge.svg)](https://github.com/PeakURL/PeakURL/actions/workflows/ci.yml)
[![Containers](https://github.com/PeakURL/containers/actions/workflows/publish-image.yml/badge.svg)](https://github.com/PeakURL/containers/actions/workflows/publish-image.yml)
[![CLI](https://github.com/PeakURL/CLI/actions/workflows/publish.yml/badge.svg)](https://github.com/PeakURL/CLI/actions/workflows/publish.yml)
[![Docker](https://img.shields.io/docker/pulls/peakurl/peakurl?label=Docker&logo=docker&color=2496ED&labelColor=2f3136&style=flat)](https://hub.docker.com/r/peakurl/peakurl)
[![NPM](https://img.shields.io/npm/dm/peakurl?label=NPM&logo=npm&color=CB3837&labelColor=2f3136&style=flat)](https://www.npmjs.com/package/peakurl)
[![WordPress](https://img.shields.io/wordpress/plugin/dt/peakurl?label=WordPress&logo=wordpress&color=21759B&labelColor=2f3136&style=flat)](https://wordpress.org/plugins/peakurl/)
[![Chrome](https://img.shields.io/chrome-web-store/users/bjnaehckdlmehelmlgikjbojbdcanimg?label=Chrome&logo=googlechrome&color=4285F4&labelColor=2f3136&style=flat)](https://chromewebstore.google.com/detail/peakurl/bjnaehckdlmehelmlgikjbojbdcanimg)
[![Firefox](https://img.shields.io/amo/dw/peakurl?label=Firefox&logo=firefoxbrowser&color=FF7139&labelColor=2f3136&style=flat)](https://addons.mozilla.org/en-US/firefox/addon/peakurl/)

**PeakURL Community Edition** is a self-hosted URL shortener and link management platform for businesses, teams, and developers. Run it on your own domain and keep control of your branded links and click analytics.

Built with a React dashboard, high-throughput in-memory caching (Redis and APCu), and a PHP 8.3 runtime, PeakURL serves as a fast, private, self-hosted alternative to Bitly, Dub, and YOURLS.

![PeakURL dashboard](.github/images/PeakURL_Dashboard.jpg)

_Dashboard preview with illustrative demo data._

## Why PeakURL

- **Global Dashboard Search**: Use the header search icon or Cmd/Ctrl+K to find links, people, settings, and tools, with results limited to your permissions.
- **Branded Short Links**: Create custom, memorable short URLs with customized slugs, titles, and social share metadata.
- **High-throughput redirects** use multi-tier caching with Redis, APCu, and filesystem drivers. Warm links can skip the database lookup for their destination and rules.
- **Data Safeguards & Trash Protection**: Built-in soft-delete safety net with configurable retention windows (7–90 days or indefinite) and 1-click link restoration.
- **Chronological Activity & Audit Logging**: Searchable audit trail logging administrative link updates, status toggles, user logins, and security events.
- **One-Click In-App Updates**: Effortless maintenance with automated SHA-256 release checksum verification and hands-free database migrations.
- **Privacy-First Local GeoIP Analytics**: Local MaxMind GeoLite2 City resolution for countries, cities, and regions with zero third-party tracking.
- **Detailed Click Analytics**: Track total clicks, unique visitors, referrers, devices, operating systems, and browsers in real time.
- **Comprehensive Security & 2FA**: Two-factor authentication (TOTP), Cloudflare Turnstile & Google reCAPTCHA v3 bot defense, and hashed secrets.
- **Global Localization**: Native multi-language dashboard translated into [26 languages](https://go.peakurl.org/p1855) with full bidirectional (LTR & RTL) support.
- **Site Health & Diagnostics**: Real-time diagnostic dashboard monitoring PHP environment, database status, active cache driver, and directory write permissions.
- **Flexible Root Domain Routing**: Configure your homepage to display a customizable landing page, redirect to a marketing URL, or show the login screen.
- **Developer-Ready API & Webhooks**: Clean RESTful endpoints, user-owned API keys, real-time webhook event dispatching, and terminal CLI automation.
- **Seamless Bulk Import & Portability**: Animated progress tracking for bulk uploads, 1-click YOURLS migration, and full CSV/JSON/XML data export.

### Why Self-Host PeakURL?

| Feature                      | PeakURL (Self-Hosted)                                                               | Commercial SaaS (Bitly, Dub, Rebrandly)                             | Legacy PHP Scripts (YOURLS)           |
| :--------------------------- | :---------------------------------------------------------------------------------- | :------------------------------------------------------------------ | :------------------------------------ |
| **Pricing & Limits**         | **Free for personal and internal business use (unlimited clicks and links)**        | High monthly subscriptions, paywalled custom domains & click limits | Free                                  |
| **Data Privacy & Ownership** | **100% Private (Your server, database, and telemetry)**                             | Third-party tracking, vendor lock-in, external compliance risks     | Self-hosted                           |
| **Redirection Latency**      | **Sub-millisecond (< 0.1ms)** with Redis & APCu in-memory caching                   | Cloud network latency & shared edge queues                          | Relational DB query on every click    |
| **Data Safeguards & Trash**  | **Built-in Trash retention (7–90d) & 1-click audit restoration**                    | Varies / permanent drops on lower tiers                             | Immediate permanent deletion          |
| **Maintenance & Updates**    | **Automatic and manual application updates**                                        | Managed cloud infrastructure                                        | Manual FTP file uploads & SQL scripts |
| **Activity & Audit Logging** | **Searchable chronological audit trail with exact user attribution**                | Enterprise tiers only                                               | None                                  |
| **Bot & Abuse Prevention**   | **Cloudflare Turnstile & Google reCAPTCHA v3 built-in**                             | Included only in higher tiers                                       | Requires third-party plugins          |
| **Official Ecosystem**       | **CLI, WordPress Plugin, Chrome & Firefox Extensions, Docker**                      | Varies by provider / closed API limits                              | Community plugins only                |
| **User Roles & Security**    | **Admin, Editor, custom roles, 2FA (TOTP), API keys**                               | Included only in expensive enterprise tiers                         | Basic single-user auth                |
| **Internationalization**     | **[26 Native Languages](https://go.peakurl.org/p1855) with full LTR & RTL layouts** | English-only or limited languages                                   | Limited translation files             |

## Performance & Caching

PeakURL’s multi-tier caching engine supports high-throughput redirection on shared hosting, single-server installs, and deployments with several web servers. Each request uses one active driver. A warm lookup by case-sensitive short code or alias supplies the destination and link rules without repeating the link-table query.

```mermaid
flowchart TD
    Req["Visitor opens a short link"] --> Driver{"Cache available and enabled?"}
    Driver -->|Yes| Cache{"Look up this installation's code or alias"}
    Driver -->|No| DB[("MySQL / MariaDB link lookup")]
    Cache -->|Cached link| Rules["Check status, expiration, and access rules"]
    Cache -->|Cached miss| Missing["Handle missing link"]
    Cache -->|Miss or invalidated entry| DB
    DB -->|Found| Warm["Cache link when enabled and within TTL"]
    DB -->|Missing| Negative["Cache miss when negative TTL is enabled"]
    Warm --> Rules
    Negative --> Missing
    Rules -->|Allowed| Redirect["Redirect to destination"]
    Rules -->|Restricted or expired| Restricted["Apply the link's access or expiration policy"]
```

### Cache Drivers

In **Settings → Performance**, Automatic tries Redis, APCu, then filesystem storage. If none is usable, PeakURL reads links directly from the database.

| Driver              | Best for                                                | Storage scope                                                                                   |
| :------------------ | :------------------------------------------------------ | :---------------------------------------------------------------------------------------------- |
| **Redis**           | Production VPS and multi-server deployments             | Installation-specific keys in the configured Redis database. Sites can safely share a database. |
| **APCu**            | Single-server PHP-FPM deployments                       | Installation-specific keys in the PHP worker pool’s shared memory.                              |
| **Filesystem**      | Shared hosting and cPanel                               | An installation-specific directory under `content/cache/` or `PEAKURL_CACHE_PATH`.              |
| **Direct Database** | Development, debugging, or hosts without a usable cache | MySQL or MariaDB serves each link lookup.                                                       |

### Grafana k6 Stress Test

PeakURL ran [Grafana k6](https://k6.io/) against a Redis-backed cloud VPS with 5,000 seeded short links, ramping from 50 to more than 100 concurrent virtual users. The run predates installation-scoped cache keys. [Benchmark setup and results](https://peakurl.org/blog/peakurl-caching-engine-architecture-performance#3-high-concurrency-stress-testing-benchmark-results)

- **100% redirect success.** All 6,535 requests returned HTTP 302 with a `Location` header pointing to the expected destination.
- **Zero failed checks or dropped requests.** All 19,605 k6 checks passed. [Published k6 output](https://cms.peakurl.org/assets/uploads/2026/09/live-load-test-results.webp)

### Cache Latency and Throughput

The published benchmark also timed 25,000 retrievals inside PHP and reported peak HTTP throughput by driver. Redis retrieved records about **3× faster than direct database reads** and reached **approximately 8,400 requests per second**.

| Driver          | Raw retrieval |    Peak throughput |
| :-------------- | ------------: | -----------------: |
| Direct Database |      0.265 ms |    ~420 requests/s |
| Filesystem      |      0.180 ms |  ~2,850 requests/s |
| Redis           |      0.090 ms |  ~8,400 requests/s |
| APCu            |      0.045 ms | ~12,200 requests/s |

### Memory Footprint

The same benchmark reported the following cache storage estimates. Allow separately for the PHP workers, database, and web server when sizing a host.

| Active links | Redis RAM | APCu RAM | Filesystem disk |
| :----------- | --------: | -------: | --------------: |
| 1,000        |   ~1.4 MB |  ~0.4 MB |         ~0.3 MB |
| 10,000       |   ~4.5 MB |  ~3.8 MB |         ~3.0 MB |
| 100,000      |    ~35 MB |   ~34 MB |          ~28 MB |
| 1,000,000    |   ~320 MB |  ~310 MB |         ~260 MB |

### Additional Cache Features

- **Negative caching** avoids repeated link-table lookups for the same missing code. Found links default to one hour and misses to one minute. Set either lifetime to zero to disable caching for that result.
- **Link invalidation** covers old and new identifiers when links change, including across workers using different cache drivers.
- **Dashboard management** under **Settings → Performance** lets admins set the preferred driver, adjust lifetimes, and purge the installation’s active backend and disk cache.
- **System status monitoring** under **Tools → System Status** shows the active driver, fallback status, and available installation-level storage metrics.

## Administrative & Operational Safeguards

Self-hosting should never mean compromising on reliability, security, or maintenance ease. PeakURL is engineered with enterprise-grade operational safeguards designed to keep your infrastructure secure, your data protected, and your administrative overhead minimal:

### 1. Zero-Friction One-Click Updates

Maintaining a self-hosted platform should never feel like a chore. PeakURL eliminates manual FTP uploads, risky manual SQL migrations, and terminal commands:

- **In-App Dashboard Updater**: Check for new releases and apply updates with a single click from `Settings → Updates`.
- **SHA-256 Checksum Verification**: Every package is cryptographically verified against official release hashes before unpacking to ensure file integrity.
- **Automated Database Migrations**: Schema upgrades are versioned and executed automatically during first boot with zero manual SQL intervention.

### 2. Data Safeguards & Trash Protection

Accidental deletions can break marketing campaigns, documentation links, and active QR codes. PeakURL provides a built-in safety net:

- **Soft-Delete Trash Bin**: Deleted links are placed in a dedicated Trash repository rather than being permanently removed from the database.
- **Configurable Auto-Purge**: Set retention windows between 7 to 90 days, or retain trashed links indefinitely based on your compliance policy.
- **One-Click Restoration**: Restore any link instantly with all historic click metrics, custom aliases, and targeting rules fully intact.
- **Relational Integrity Safeguards**: Database foreign keys use `ON DELETE SET NULL` to preserve historical audit records and prevent corrupted analytics.

### 3. Chronological Activity & Audit Trail

Ensure full operational accountability with a transparent, searchable event log (`Dashboard → Activity`):

- **Granular Mutation Logs**: Records every link creation, destination change, custom alias modification, and status toggle.
- **Security & Session Audits**: Tracks administrative sign-ins, remote session revocations, password updates, and API key generation.
- **Contextual Attribution**: Every log entry captures the exact timestamp, actor username, IP address, and changed parameters.

### 4. Real-Time Site Health & Environmental Diagnostics

Proactively monitor server performance and identify potential bottlenecks from the diagnostic dashboard (`Tools → System Status`):

- **Runtime Environment**: Verifies PHP version, Zend OPcache acceleration, and active PHP extensions.
- **Database & Cache Health**: Reports the database connection, table prefix, active cache driver, and storage metrics available for this installation.
- **Storage & GeoIP Freshness**: Confirms directory write permissions and tracks the currency of your local MaxMind GeoLite2 City database.

### 5. Authentication Hardening & Abuse Defense

- **Two-Factor Authentication (TOTP)**: Secure admin and editor accounts using standard authenticator apps (Google Authenticator, 1Password, Bitwarden) with emergency backup recovery codes.
- **Automated Bot Prevention**: Defend public login and password recovery forms with native Cloudflare Turnstile and Google reCAPTCHA v3.
- **Active Session Management**: Inspect connected browser sessions with device icons and revoke unrecognized sessions remotely.
- **Hashed Secrets at Rest**: Passwords, API keys, and link passwords are cryptographically hashed; secret values are never exposed or stored in plaintext.

### 6. Webhook Delivery History & Retention Safeguards

Outbound webhooks include safeguards that prevent historical payload buildup while keeping real-time event dispatch resilient:

- **Per-Webhook Retention Policies**: Configure custom retention periods (`Indefinitely`, `7 days`, `30 days` default, or `90 days`) per webhook subscription to govern completed delivery lifetimes.
- **Automated Scheduled Cleanup**: Periodic background maintenance (`WebhookDeliveryJob`) purges expired completed records strictly based on `completed_at` timestamps using bounded batch deletions without triggering immediate purges on setting saves.
- **Active State Protection**: Active deliveries in `pending` and `processing` states are protected from manual deletion or automated cleanup to safeguard retry sequences and in-flight dispatches.
- **Atomic Individual Deletion & Manual Bulk Clear**: Operators can selectively delete individual terminal (`delivered` or `failed`) delivery logs—permanently wiping replay payloads—or clear entire completed delivery histories across all pages in a single atomic operation.
- **Concurrency Protections**: Atomic conditional DELETE operations and joined policy cleanup recheck terminal delivery status (`delivered` or `failed`), non-null completion, active retention policy (`> 0`), and completion age against cutoff time directly in the DELETE predicate to protect deliveries modified or retried concurrently.

## Getting Started

PeakURL is designed to be installed through its built-in web installer.

If you want the fastest path to a working install:

1. Download the latest release from [PeakURL.org/download](https://peakurl.org/download)
2. Extract it on your domain or subdirectory
3. Visit your site root in the browser
4. Complete the three-step installer
5. Open the dashboard and start creating links

For installation, setup, usage, and product documentation, start here:

- [PeakURL.org Docs](https://go.peakurl.org/docs)
- [Full Setup Tutorial (Video)](https://youtu.be/Xal8Qp5VPrc)

If you are migrating from YOURLS, you can export your links with the
[`YOURLS to PeakURL` plugin](https://go.peakurl.org/yourls-to-peakurl)
and then import them from the PeakURL dashboard through `Bulk Import`. Read the full migration guide here: [Migrating from YOURLS to PeakURL: The Complete Modernization Guide](https://go.peakurl.org/p2000).

## Installation

PeakURL is built to feel familiar on shared hosting, VPS setups, and standard
PHP environments. You do not need a separate control panel application or a
complex deploy process to get started.

### System Requirements

- **PHP**: PHP 8.3 or later
- **Required Extensions**: `pdo`, `pdo_mysql`, `mbstring`, `openssl`, `json`, and `curl` enabled (with `intl` and `zip` recommended)
- **Database**: MySQL 5.7 or later, or MariaDB 10.4 or later
- **Web Server**: Apache with `mod_rewrite`, or an equivalent supported web-server configuration

### 1. Start the installer

Upload the latest release to your site, then visit your site root in the
browser. PeakURL detects a fresh install automatically, opens the installer,
and tells you exactly what it needs before it writes your `config.php`.

All three steps share a responsive layout with light/dark
themes. Use the theme button to change the browser's saved preference.

![PeakURL installer welcome screen](.github/images/PeakURL_Install_1.jpg)

The welcome screen reviews the information you’ll need: database credentials and
administrator details. Choose the site language, then follow the pin:

1. **Begin setup**: open the database connection form.

### 2. Connect your database

Enter your MySQL or MariaDB details and continue. PeakURL writes the bootstrap
configuration for you and prepares the install for the final setup step.

![PeakURL installer database setup](.github/images/PeakURL_Install_2.jpg)

This step is designed for real-world hosting environments, so it works well
whether your database is local, remote, or managed through a hosting panel.

The pins highlight the main parts of this step:

1. **Connection details**: enter the database name, username, password, and host supplied by your hosting provider.
2. **Advanced**: confirm the port (default `3306`) and table prefix (default `peakurl_`). Prefixes support letters, numbers, and underscores.
3. **Save and continue**: verify the connection, write the runtime configuration, and proceed.

The screenshot uses example database credentials; enter the values supplied by
your hosting provider.

### 3. Create the first administrator

Once the database is connected, choose your site title and create the first
administrator account. PeakURL signs you in immediately after installation, so
you can move straight into the dashboard.

![PeakURL installer admin account setup](.github/images/PeakURL_Install_3.jpg)

Enter a site title and the administrator’s username, recovery email and password. Select **Install PeakURL** to create the site and sign in.

After signing in for the first time, the PeakURL Community Edition dashboard invites you to [get a free license key](https://peakurl.org/license). You can close the invitation and keep using the app. Request your key on PeakURL.org and enter it under **Settings → License**. Keys use the format `PeakURL-01234-56789-ABCDE-FGHJK-MNPQR-STVWZ`. The local installer works without contacting PeakURL.org. Activation and daily validation use outbound HTTPS to `api.peakurl.org`. During a service outage, PeakURL retains the last confirmed registration and continues serving links. Free registration enables short-link QR codes, expiration settings, link restoration, health monitoring, bulk imports, additional user and role management, external REST API access and key creation, automated full exports, webhooks, MCP, and new installations from the official plugin directory. Application updates, reinstallation, manual exports, security maintenance, and existing plugin updates work without registration. Deactivation suspends registered features and integrations. PeakURL retains existing data, credentials, and configurations. Ordinary links and public redirects continue to work. See the [Community Edition feature comparison](https://peakurl.org/licensing#community-edition). The software terms are available under **About PeakURL**.

Use **Manage licenses** to replace a lost key or release an assignment if the original server is unavailable. Replacing a key leaves its current assignment in place. To move the key to an independent installation, deactivate it first. For a server move or backup restore, keep the database and the original `PEAKURL_AUTH_KEY` and `PEAKURL_AUTH_SALT` together. Update the site URL when the hostname changes. Containers serving the same installation share these values and the same database. For an independent copy, install into a fresh database with its own key and import the links. Running two copies of the same database also copies the installation identity.

### 4. Start using PeakURL

After installation, PeakURL signs you in and opens **Overview**, where you can review traffic, devices, locations, and recent activity.

![PeakURL dashboard overview with demo data](.github/images/PeakURL_Dashboard.jpg)

_Illustrative demo data; a new installation starts without link or click history._

The dashboard shows summary metrics, click and visitor trends, recent clicks,
devices, browsers, operating systems, country totals, and recent activity.
The sidebar also provides link publishing and bulk import tools, user management,
and settings for sessions, API keys, integrations, mail, updates, and location
data. The dashboard supports [26 languages](https://go.peakurl.org/p1855) with full RTL/LTR layouts.

For the full product guide and current feature details, visit
[peakurl.org/docs](https://go.peakurl.org/docs).

If you want the latest public install package, use
[peakurl.org/latest.zip](https://go.peakurl.org/latest.zip).

### Alternative: Docker Deployment

If you prefer running PeakURL in a containerized environment, official production-ready images are published on Docker Hub and GitHub Packages:

```bash
docker run -d \
  --name peakurl \
  -p 80:80 \
  -e DB_HOST=your-db-host \
  -e DB_NAME=peakurl \
  -e DB_USER=peakurl \
  -e DB_PASSWORD=your-secret-password \
  peakurl/peakurl:latest
```

For a complete production stack configured with Redis and MariaDB via Docker Compose, read the full tutorial: [Run PeakURL with Docker: A Guide to Self-Hosting Your URL Shortener](https://go.peakurl.org/p1920).

## Official Ecosystem & Tools

PeakURL extends beyond the web dashboard with an official suite of tools, integrations, and extensions designed to streamline link creation, browser productivity, and developer automation:

```mermaid
flowchart TD
    subgraph Clients["Publishing & Client Interfaces"]
        Web["React Dashboard<br/>(26 Native Languages)"]
        Ext["Browser Extensions<br/>(Chrome &amp; Firefox)"]
        CLI["Terminal CLI<br/>(<code>npx peakurl</code>)"]
        WP["WordPress Plugin<br/>(Auto-Shorten Posts)"]
        API["REST API &amp; Webhooks<br/>(Automation Pipelines)"]
    end

    subgraph Core["PeakURL Runtime Engine"]
        Security["Security &amp; Auth<br/>(2FA, Turnstile, Session Manager)"]
        CacheMgr["CacheManager<br/>(Auto Negotiation Engine)"]
        Safeguards["Data Safeguards<br/>(Trash Bin &amp; Audit Logs)"]
    end

    subgraph Storage["Storage &amp; Acceleration Layer"]
        Cache["Active cache driver<br/>(Redis / APCu / Filesystem)"]
        Database[("MariaDB / MySQL<br/>(Versioned Schema)")]
        GeoIP["Local MaxMind GeoIP<br/>(Zero Third-Party Tracking)"]
    end

    Web & Ext & CLI & WP & API --> Security
    Security --> CacheMgr
    Security --> Safeguards
    CacheMgr <--> Cache
    CacheMgr <--> Database
    Safeguards --> Database
    Security -.-> GeoIP
```

- **[Browser Extensions for Chrome & Firefox](https://go.peakurl.org/p1923)**: Create custom branded short links, customize aliases, and generate QR codes in one click directly from your browser toolbar. Available on the [Chrome Web Store](https://go.peakurl.org/get-chrome-extension) and [Firefox Add-ons](https://go.peakurl.org/get-firefox-addon).
- **[PeakURL Command-Line Interface (CLI)](https://go.peakurl.org/p1894)**: Create and manage short links, inspect site status, download and update core packages, and manage activity, scheduled jobs, and webhook deliveries from your terminal or CI/CD pipelines (`npx peakurl` or `npm i -g peakurl`).
- **[PeakURL for WordPress Plugin](https://go.peakurl.org/p1800)**: Automatically generate branded short links for posts, pages, and custom post types directly within your WordPress publishing workflow. Available on [WordPress.org](https://go.peakurl.org/get-wordpress-plugin).
- **[Official Docker Containers](https://go.peakurl.org/p1920)**: Launch containerized PeakURL instances with Redis and MariaDB in seconds using pre-built Docker and Docker Compose images.
- **[Global Multi-Language Support](https://go.peakurl.org/p1855)**: Fully localized across 26 languages with native bidirectional (LTR & RTL) layout rendering for global teams.

### CLI quick start

View the available commands without connecting to a site:

```sh
npx peakurl -h
npx --yes peakurl@latest -h
```

The second command explicitly checks the current published release. Use
`npx peakurl <command> -h` for command-specific options and examples.

Preview the PeakURL CLI help and supported commands below:

![PeakURL CLI help and supported commands](.github/images/peakurl-cli.jpg)

## Technical Guides & Architecture Deep Dives

Explore our in-depth engineering breakdowns, deployment walkthroughs, and operational guides from the [PeakURL Blog](https://peakurl.org/blog):

| Guide / Architecture Article                                                                                     | Focus Area            | Overview                                                                                                                                                               |
| :--------------------------------------------------------------------------------------------------------------- | :-------------------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **[High-Throughput Link Redirection: Inside the PeakURL Caching Engine](https://go.peakurl.org/p1934)**          | Caching & Performance | Architectural deep-dive into multi-tier Redis and APCu caching, raw lookup latency and redirect throughput benchmarks, and negative caching against 404 bot stampedes. |
| **[Run PeakURL with Docker: A Guide to Self-Hosting Your URL Shortener](https://go.peakurl.org/p1920)**          | Container Deployment  | Step-by-step tutorial on containerized deployment, configuring Redis & MariaDB with Docker Compose, and managing persistent volumes.                                   |
| **[PeakURL Extensions: Create Short Links in Chrome & Firefox](https://go.peakurl.org/p1923)**                   | Browser Productivity  | Comprehensive setup and feature guide for the official browser extensions, enabling one-click link shortening and QR code generation.                                  |
| **[PeakURL CLI: Supercharge Your Link Management & Automation from the Terminal](https://go.peakurl.org/p1894)** | Developer Automation  | Complete CLI guide covering terminal-based link creation, JSON output parsing, and integrating PeakURL into CI/CD pipelines.                                           |
| **[How to Use PeakURL for WordPress: Complete Setup and URL Shortening Guide](https://go.peakurl.org/p1800)**    | CMS Integration       | Step-by-step walkthrough on integrating the official WordPress plugin to automatically shorten URLs for published posts and pages on your branded domain.              |
| **[PeakURL Is Now Available in 26 Languages](https://go.peakurl.org/p1855)**                                     | Internationalization  | Overview of PeakURL's localization infrastructure, supporting 26 native languages, bidirectional (LTR/RTL) rendering, and community translation workflows.             |

## Community Edition licensing

PeakURL Community Edition is licensed under the [Sustainable Use License v1.0](LICENSE). Self-host for personal or internal business use with unlimited links and clicks and no recurring software subscription fees. You can customize your installation and share ordinary public short links, including for your own marketing. For commercial licensing, including offering PeakURL itself to customers as a service, [contact PeakURL](https://peakurl.org/contact).

Keep the applicable copyright and license notices. Include a prominent modification notice when you distribute a modified copy. See the [Community Edition licensing guide](https://peakurl.org/licensing) for usage and contributions.

See the [credits](CREDITS.txt) for contributor and third-party notices. Official integrations have their own licenses.

## Support the Project

If you use PeakURL in production, client work, or internal tooling, sponsorship helps support ongoing maintenance, releases, documentation, and long-term development.

[Become a sponsor](https://peakurl.org/sponsor) to claim your spot on the homepage and GitHub repository!

### Wall of Love

A huge thank you to everyone who has contributed to keeping PeakURL running.

#### Founder & Maintainer

- **Abd Ur Rehman** - [Independent Solo Maintainer](https://go.peakurl.org/author)

#### Company Sponsors

Help keep PeakURL actively maintained and free for everyone. [Become a sponsor](https://peakurl.org/sponsor) to feature your company's logo here and on the homepage.

#### Community Supporters

- [Abdellah Chelli](https://go.peakurl.org/bmc1)
- [Sapperlott](https://go.peakurl.org/bmc2)

[Buy Me a Coffee](https://buymeacoffee.com/PeakURL) to join the community supporters.

## Contributing

Contributions are welcome.

Before opening a pull request, please read:

- [Contributing Guide](CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Security Policy](SECURITY.md)
- [Development Environment Setup](docs/dev/DEVELOPMENT.md)
- [Linting and Formatting](docs/dev/LINTING.md)
- [TypeScript Guide](docs/dev/TYPESCRIPT.md)
