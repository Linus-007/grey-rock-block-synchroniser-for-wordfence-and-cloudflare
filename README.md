# Grey Rock Block Synchroniser for Wordfence and Cloudflare

Grey Rock Block Synchroniser for Wordfence and Cloudflare synchronises IP addresses blocked by Wordfence with Cloudflare so unwanted traffic can be stopped at Cloudflare's network edge before it reaches the WordPress server.

![Version](https://img.shields.io/badge/version-1.3.24-blue)
![Tested with WordPress 7.2](https://img.shields.io/badge/WordPress-tested%20with%207.2-blueviolet)
![Licence](https://img.shields.io/badge/licence-GPLv2-blue)

> **Important:** This plugin is not affiliated with Wordfence or Cloudflare.

## Name and identity

**Grey Rock Block Synchroniser for Wordfence and Cloudflare** is developed by Greyscale Zone.

The name *Grey Rock* reflects the defensive principle of remaining unresponsive and unrewarding to hostile or manipulative behaviour. Automated attackers similarly depend on finding systems that respond predictably or expose useful weaknesses. The plugin applies that concept by moving Wordfence block intelligence to Cloudflare's network edge.

The public package uses these technical identifiers:

- plugin directory: `grey-rock-block-synchroniser-for-wordfence-and-cloudflare`;
- main plugin file: `grey-rock-block-synchroniser-for-wordfence-and-cloudflare.php`;
- GitHub repository: `grey-rock-block-synchroniser-for-wordfence-and-cloudflare`;
- release ZIP: `grey-rock-block-synchroniser-for-wordfence-and-cloudflare.zip`.

Existing WordPress option names, hooks, database table names and the `WPCF\FirewallSync` PHP namespace remain unchanged for backwards compatibility.

## What the plugin does

The plugin reads current Wordfence IP blocks and historical events recorded as `blocked:waf` and `blocked:wordfence`, then sends qualifying public IP addresses to Cloudflare using one of two modes. Historical plugin-block hits require current IP-block authority; request counts alone cannot establish scope or expiry. Throttles are not forwarded as IP blocks.

Grey Rock supports the current Wordfence release only. Active IP blocks are read through `wfBlock::ipBlocks(true)`, and historical WAF synchronization resolves the event table through `wfDB::networkTable('wfHits')`. Older Wordfence releases and removed interfaces such as `wfBlock::getBlocks()` are intentionally unsupported. If a required current Wordfence interface is unavailable, synchronization fails instead of silently continuing with partial Wordfence data.

Historical synchronization is configurable:

- lookback period: 1, 3, 6, 12 or 24 hours;
- minimum blocked events per IP address: 1 through 100;
- default lookback: 24 hours;
- default threshold: 1 event.

Repeated events from the same address are deduplicated before synchronization. Private, reserved and invalid addresses are rejected.

### Zone Access Rules

Creates Cloudflare blocks for one zone.

Use this mode when the Wordfence blocks should protect one Cloudflare zone.

### Account IP List

Adds addresses to a reusable account-level Cloudflare IP list.

Use this mode when several domains or Cloudflare zones should share the same list.

**An Account IP List does not block traffic by itself.** You must create a Cloudflare Custom Rule in every zone that should use the list.

### CVE-2026-115560 — Plugin non-applicability

**Status: Not applicable to the reviewed Grey Rock plugin code.**

The documented security assessment found no plugin execution path
meeting the PHP session-handling conditions for CVE-2026-115560.
Grey Rock does not initiate PHP sessions, change session
serialisation handlers at runtime, or manipulate session
upload-progress functionality.

No plugin runtime impact has been identified. This assessment
does not establish that the hosting PHP runtime or other
WordPress components are unaffected.

PHP has fixed CVE-2026-115560 upstream. Grey Rock retains the original
assessment and approval for audit purposes. The release process no longer
uses that exception. Administrators should check their installed PHP build
with their hosting provider.
See [SECURITY.md](SECURITY.md) for details.

## Vulnerability disclosure

Report suspected security vulnerabilities privately through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/vdp/93e19a8b-539d-4806-a049-c03394124ead) or the alternative private reporting procedure in [SECURITY.md](SECURITY.md). Do not disclose suspected vulnerabilities in public issues. Participation in this programme is not a security certification or completed independent code audit.

## Compatibility

- Requires stable WordPress 7.0 or later.
- WordPress compatibility target 7.2, as declared in the plugin metadata.
- Requires PHP 8.2 or later, using a security-patched PHP release.
- Supports only the current Wordfence release.
- The compatibility target is the stable Wordfence release resolved from WordPress.org at validation time; check the recorded installed version and block API probe results.
- Older Wordfence releases are not supported.

Future stable WordPress major releases are eligible without a 7.x maximum, subject to compatibility validation. Alpha, beta, RC and development builds are not automatically supported. WordPress core checks the minimum during site and network activation; Grey Rock adds a stable-release activation check and disables initialization on unsupported active installations after a core downgrade. Deactivation remains available.

Disposable integration and release checks resolve the latest stable WordPress release and verify the actual installed version. `Tested up to` records the existing compatibility target, not an upper support limit or a claim that this working tree has passed live integration.

## Requirements

You need:

- WordPress;
- Wordfence installed and active;
- a Cloudflare account containing the relevant domain or domains;
- a restricted Cloudflare API token;
- the Cloudflare identifiers required by the selected mode.

A Cloudflare Global API Key is not required and should not be used.

## Installation

### GitHub release

1. Open the repository Releases page.
2. Download `grey-rock-block-synchroniser-for-wordfence-and-cloudflare.zip`.
3. In WordPress, open **Plugins → Add Plugin → Upload Plugin**.
4. Select the ZIP file.
5. Install and activate the plugin.
6. Open **Grey Rock Block Synchroniser** in the WordPress administration menu.

### Repository installation

Clone the repository:

```bash
git clone https://github.com/Linus-007/grey-rock-block-synchroniser-for-wordfence-and-cloudflare.git
```

Copy the contents of `src/` together with the repository-root `readme.txt` into:

```text
wp-content/plugins/grey-rock-block-synchroniser-for-wordfence-and-cloudflare/
```

The installed directory should contain:

```text
grey-rock-block-synchroniser-for-wordfence-and-cloudflare/
├── grey-rock-block-synchroniser-for-wordfence-and-cloudflare.php
├── readme.txt
├── uninstall.php
├── assets/
├── includes/
└── languages/
```

## Multisite administration

When the plugin is network activated:

- **Network Admin** manages the shared Cloudflare configuration, scheduling method and synchronization interval.
- Network API tokens stay private to Network Admin. A new site-specific override requires its own token; it does not copy the network token.
- **Synchronise Network Now** processes every site that inherits the Network Admin configuration.
- `sync-network --due` and `sync-network --force` process only sites that inherit the Network Admin configuration.
- Sites using independent site-specific settings are excluded from network synchronization and continue to use their own controls.
- Saving Network Admin scheduling settings reschedules every inheriting site.
- Selecting **External scheduler** or **Manual synchronization only** removes Grey Rock's synchronization WP-Cron event from every inheriting site.
- Hourly cleanup remains scheduled separately from synchronization.
- Each site retains its own **Synchronisation Log** and **Manual IP Block** pages.
- Site Admin shows only the current site's Synchronisation Log, including when that site inherits Network Admin configuration.
- Network Admin provides a combined **Synchronisation Log** containing recent records from every site.
- Manual Account List Management requires a reason when adding an address and stores that reason with the Cloudflare list item.
- Site-level cleanup and reconciliation require an isolated destination. Network synchronisation can reconcile a shared Account IP List.

## Cloudflare setup for new users

### Recommended design: Account IP List

Account IP List mode is recommended for new installations and WordPress
multisite networks. Grey Rock maintains one Cloudflare account-level IP
list. A Cloudflare Custom Rule in each protected zone blocks addresses in
that list.

An Account IP List does not block traffic by itself.

### Step 1: Confirm that Cloudflare protects the domain

1. Sign in to the correct Cloudflare account.
2. Confirm that the domain is active.
3. Confirm that DNS records which should receive Cloudflare protection are
   proxied through Cloudflare.

### Step 2: Create the IP list

Open:

    Cloudflare Dashboard → Settings → Configurations → Lists

Then:

1. Select **Create new list**.
2. Enter `wordfence_hot_blocklist`.
3. Choose **IP** as the list type.
4. Add an optional description.
5. Create the list.

Use lowercase letters, numbers and underscores in the list name.

Enter this value in Grey Rock:

    wordfence_hot_blocklist

Do not enter the dollar sign in the plugin.

### Step 3: Create the restricted API token

Open the Cloudflare API Tokens page and create a custom token.

Configure:

| Setting | Value |
|---|---|
| Permission scope | Account |
| Permission | Account Filter Lists: Edit |
| Account resources | The account that owns the list |

The API token must be able to read the list, read list items, add addresses
and remove addresses. **Edit** grants the required create, read, update,
delete and list access.

The token does not need DNS editing permission. Do not use the Global API
Key.

Cloudflare may also expose the underlying API permission name as
**Account Rule Lists Write**.

### Step 4: Copy the Account ID

1. Open the Cloudflare account or a zone Overview page.
2. Locate the API section.
3. Copy the 32-character **Account ID**.

The Account ID is not the account name or domain name.

### Step 5: Configure Grey Rock

Open:

    WordPress Admin → Grey Rock Block Synchroniser

For shared multisite settings:

    Network Admin → Grey Rock Block Synchroniser

Configure the fields in this order:

1. Select **Account IP List**.
2. Paste the restricted Cloudflare API token.
3. Paste the Account ID.
4. Enter `wordfence_hot_blocklist` as the List Name.
5. Select the scheduling method.
6. Select the synchronisation interval.
7. Select the historical WAF lookback.
8. Select the historical block threshold.
9. Optionally enter a DNS-only DDNS hostname in **DDNS domain**.
10. Optionally enable **Administrator allow list**.
11. Save the settings and confirm the read-only resolved addresses.

Grey Rock resolves Cloudflare's internal List ID automatically. The
DDNS feature is optional and does not require DNS editing permission.

### Step 6: Create the Cloudflare blocking rule

Repeat this step in every Cloudflare zone that should use the list.

Open:

    Cloudflare zone → Security rules → Create rule → Custom rules

In the older Cloudflare dashboard:

    Cloudflare zone → Security → WAF → Custom rules

Configure:

1. Enter a descriptive rule name.
2. Select the expression editor.
3. Enter:

    ip.src in $wordfence_hot_blocklist

4. Select **Block** as the action.
5. Deploy the rule.

The dollar sign identifies a Cloudflare list variable.

To restrict the rule to one hostname:

    ip.src in $wordfence_hot_blocklist
    and http.host eq "example.com"

To restrict the rule to several hostnames:

    ip.src in $wordfence_hot_blocklist
    and http.host in {"example.com" "www.example.com"}

### Step 7: Validate the configuration

1. Select **Validate Saved Cloudflare Configuration**.
2. Confirm that validation succeeds.
3. Enter a safe public test IP address that:
   - is not your current public IP;
   - is not already intentionally blocked; and
   - does not belong to a required production service.
4. Select **Run Test Block**.
5. Confirm that Grey Rock adds and removes the address.

Validation confirms API access. It does not confirm that the Custom Rule
exists.

### Step 8: Run and verify synchronisation

1. Select **Sync Now** for one site or **Synchronise Network Now** in
   Network Admin.
2. Confirm that qualifying addresses appear in the Cloudflare list.
3. Open **Synchronisation Log**.
4. Confirm that Site Admin shows only the current site's records.
5. Confirm that Network Admin combines records from every site.

A site keeps its own Synchronisation Log when it selects
**Use the Network Admin configuration**. Configuration inheritance controls
Cloudflare settings; it does not merge site logs.

### Official Cloudflare documentation

- [Create a list](https://developers.cloudflare.com/waf/tools/lists/create-dashboard/)
- [Create an API token](https://developers.cloudflare.com/fundamentals/api/get-started/create-token/)
- [API token permissions](https://developers.cloudflare.com/fundamentals/api/reference/permissions/)
- [Create a Custom Rule](https://developers.cloudflare.com/waf/custom-rules/create-dashboard/)
- [Use lists in expressions](https://developers.cloudflare.com/waf/tools/lists/use-in-expressions/)

## Zone Access Rules alternative

Zone Access Rules mode remains available when one WordPress site should
manage one Cloudflare zone.

Create a restricted token with:

| Scope | Resource | Permission |
|---|---|---|
| Zone | Firewall Services | Edit |
| Zone | Zone | Read |

Restrict the token to the required zone. Enter the API token and Zone ID
in Grey Rock.

Zone Access Rules mode does not use an account list or a Custom Rule.

## Finding Cloudflare identifiers

Cloudflare identifiers are normally 32-character hexadecimal values.

### Zone ID

1. Open the required domain in Cloudflare.
2. Open the zone **Overview** page.
3. Locate **Zone ID** in the API section.
4. Paste it into **Cloudflare Zone ID**.

### Account ID

1. Open the required account or zone Overview page.
2. Locate **Account ID** in the API section.
3. Paste it into **Cloudflare Account ID**.

### List Name and List ID

| Value | Example | Used for |
|---|---|---|
| List Name | `wordfence_hot_blocklist` | Plugin setup and rule expressions |
| List ID | `0123456789abcdef0123456789abcdef` | Cloudflare API requests |

Grey Rock finds the internal List ID automatically.

## DDNS-resolved administrator allow list

### Purpose

The optional DDNS-resolved administrator allow list protects an
administrator whose public IP address changes periodically.

An existing DDNS provider or DNS update service remains responsible for
maintaining a hostname such as `admin.example.com`. Grey Rock reads that
hostname and uses its publicly routable IPv4 and IPv6 results.

Grey Rock does not create or update DNS records. It also does not:

- provide a DDNS service;
- require DNS editing permission;
- create a separate Cloudflare allow rule; or
- create a second Cloudflare account list.

### DDNS hostname requirements

Enter a hostname only:

    admin.example.com

Do not enter a URL, path or port:

    https://admin.example.com/
    admin.example.com/path
    admin.example.com:443

The hostname must resolve directly to the administrator's current
public address.

If Cloudflare hosts the DDNS record, configure the dedicated DDNS
hostname as **DNS only**. Do not use a proxied hostname because the DNS
response would contain Cloudflare proxy addresses rather than the
administrator's public address.

Use a dedicated DDNS hostname. Do not reuse the public WordPress
website hostname merely to enable this feature.

Grey Rock accepts only publicly routable A and AAAA results. Private,
loopback, link-local, reserved and invalid addresses are discarded.

When DNS returns several valid public addresses, every address is
displayed and handled independently.

### Configuration procedure

1. Configure the existing DDNS provider to maintain the chosen
   hostname.
2. Use an independent DNS lookup to confirm that the hostname returns
   the administrator's current public address.
3. Open the Grey Rock settings page.
4. Enter the hostname in **DDNS domain**.
5. Select **Save settings and resolve now**.
6. Confirm that **Resolved addresses** displays the expected address
   or addresses.
7. Select **Administrator allow list**.
8. Save the settings.
9. Run **Sync Now**, run **Synchronise Network Now**, or wait for the
   next scheduled synchronisation.
10. Confirm that the trusted address is absent from the configured
    Cloudflare block destination.

The resolved-address display is read-only. DNS remains the source of
truth, so an address cannot be edited directly inside Grey Rock.

### Allow-list enforcement

When **Administrator allow list** is enabled, the effective resolved
addresses are:

- excluded from current Wordfence block candidates;
- excluded from historical Wordfence firewall-event candidates;
- removed automatically from the configured Cloudflare Account IP List
  or Zone Access Rules destination during synchronisation; and
- removed from Grey Rock's related local synchronisation records after
  Cloudflare confirms the required final state.

If Cloudflare removal fails, the synchronisation reports failure. The
local synchronisation record is retained so a later run can retry.

The feature does not create a broad Cloudflare Skip or Allow rule.
Protection applies through Grey Rock's own candidate exclusion and
automatic-removal workflow.

### DNS refresh and failure handling

Grey Rock performs a lookup when the settings are saved.

Before synchronisation, Grey Rock refreshes the hostname when the
previous lookup attempt is at least five minutes old.

Grey Rock does not update the DDNS record. The existing DDNS provider
must continue maintaining it.

A temporary DNS failure retains the last successfully resolved
addresses for up to 24 hours. During that grace period, those addresses
remain trusted.

After 24 hours without a successful lookup, the stored addresses stop
being effective until DNS resolution succeeds again.

A successful lookup replaces the previous address set. After DNS
returns a different set, an old address is no longer trusted.

Disabling **Administrator allow list** stops candidate exclusion and
automatic Cloudflare removal. The hostname may still be resolved and
displayed.

### IPv4 and IPv6 policy

IPv4 and IPv6 addresses remain exact individual addresses.

Grey Rock does not widen an IPv6 address to a `/64`, create an inferred
network range or create a CIDR allow-list entry.

### Multisite behaviour

A DDNS hostname saved in Network Admin belongs to the shared network
configuration.

Every site inheriting that configuration uses the same resolved
administrator addresses. When a trusted address is removed from the
shared Cloudflare destination, Grey Rock also clears related site-local
synchronisation records across the network.

A site using an independent site-specific configuration may use its
own DDNS hostname and administrator allow-list setting.

### Security and privacy considerations

A DNS-only DDNS hostname publishes its current address through DNS.
Use a dedicated, non-web hostname and determine whether that disclosure
is appropriate for the deployment.

DNS requests use the resolver configured on the WordPress server. The
resolver operator may receive the queried hostname and ordinary DNS
request metadata.

Grey Rock stores the following values in the WordPress database:

- the configured DDNS hostname;
- the most recently accepted public addresses;
- the last successful lookup time;
- the last lookup-attempt time;
- the lookup status; and
- a safe lookup error message, when applicable.

The plugin uninstall process removes the stored DDNS state.

## Scheduling

Grey Rock separates the synchronization policy configured in WordPress from the mechanism that wakes the plugin.

The GUI remains authoritative for the scheduling method and synchronization interval. Available intervals are:

- every minute;
- every 5 minutes;
- every 15 minutes; and
- every hour.

### WordPress WP-Cron

**WordPress WP-Cron** is the default and requires no server-level configuration.

Grey Rock registers its synchronization event at the selected interval. WP-Cron is request-driven, so an event becomes eligible at the selected time but may run later when the site receives traffic or WordPress otherwise processes cron events.

Selecting a one-minute interval does not guarantee execution on an exact minute boundary.

### External scheduler

**External scheduler** removes Grey Rock's synchronization WP-Cron event. A system scheduler then invokes a plugin-specific WP-CLI command.

The plugin does not require Docker. WP-CLI can run against an ordinary WordPress installation, a multisite network, a managed-hosting cron facility or a containerized deployment.

Single-site installation:

```bash
wp --path=/var/www/html \
  grey-rock-block-synchroniser-for-wordfence-and-cloudflare \
  sync-site --due
```

One selected site in a multisite network:

```bash
wp --path=/var/www/html \
  --url=https://example.com \
  grey-rock-block-synchroniser-for-wordfence-and-cloudflare \
  sync-site --due
```

All multisite sites inheriting Network Admin settings:

```bash
wp --path=/var/www/html \
  grey-rock-block-synchroniser-for-wordfence-and-cloudflare \
  sync-network --due
```

Replace `/var/www/html` with the actual WordPress installation path.

The external scheduler may invoke `--due` every minute regardless of the GUI interval. Grey Rock reads the saved interval and exits without synchronizing when the interval has not elapsed.

A scheduler that runs less frequently than the GUI interval becomes the limiting interval.

A skipped `--due` invocation exits successfully. For `sync-site`, WP-CLI reports that the site is not due or that External scheduler is not selected. For `sync-network`, the completion summary reports successful, not-due and disabled site counts.

Add `--quiet` to unattended commands to suppress routine informational output.

### Due-time behavior

Grey Rock records the start of every synchronization attempt.

This means:

- a successful scheduled run resets the due interval;
- a failed synchronization attempt also resets the due interval;
- selecting **Sync Now** or **Synchronise Network Now** resets the due interval; and
- a `--force` command resets the due interval.

The next `--due` invocation waits until the selected GUI interval has elapsed since that recorded attempt.

### Forced and manual synchronization

The following commands run immediately and ignore both the scheduling method and the configured interval:

```bash
wp --path=/var/www/html \
  grey-rock-block-synchroniser-for-wordfence-and-cloudflare \
  sync-site --force
```

```bash
wp --path=/var/www/html \
  grey-rock-block-synchroniser-for-wordfence-and-cloudflare \
  sync-network --force
```

These commands use the same synchronization services as **Sync Now** and **Synchronise Network Now**.

### Manual synchronization only

**Manual synchronization only** removes Grey Rock's synchronization WP-Cron event and disables automatic synchronization.

The GUI synchronization buttons and `--force` commands remain available.

### Synchronization locking

Every site-level synchronization acquires an atomic WordPress option lock before processing Wordfence and Cloudflare data.

The lock prevents a WP-Cron event, external scheduler, WP-CLI command or GUI action from running the same site's synchronization concurrently.

An abandoned lock becomes stale after 15 minutes. A later synchronization attempt may then replace it.

In multisite network synchronization, each site maintains its own lock and due-time record.

### Cleanup scheduling

Cleanup is separate from synchronization.

Grey Rock keeps its cleanup event scheduled hourly in all three scheduling modes:

- WordPress WP-Cron;
- External scheduler; and
- Manual synchronization only.

Selecting External scheduler removes only Grey Rock's synchronization WP-Cron event. It does not disable the hourly cleanup event and does not disable WordPress cron globally.

### Standard Linux systemd example

The following complete units run multisite network synchronization every minute. The plugin still obeys the interval selected in the GUI.

Determine the actual WP-CLI path first:

```bash
command -v wp
```

Example service file:

`/etc/systemd/system/grey-rock-block-synchroniser-for-wordfence-and-cloudflare.service`

```ini
[Unit]
Description=Grey Rock Block Synchroniser for Wordfence and Cloudflare
Documentation=https://github.com/Linus-007/grey-rock-block-synchroniser-for-wordfence-and-cloudflare
Wants=network-online.target
After=network-online.target
ConditionPathExists=/var/www/html/wp-config.php

[Service]
Type=oneshot
User=www-data
Group=www-data
WorkingDirectory=/var/www/html
ExecStart=/usr/local/bin/wp --path=/var/www/html grey-rock-block-synchroniser-for-wordfence-and-cloudflare sync-network --due --quiet
TimeoutStartSec=5min
StandardOutput=journal
StandardError=journal
SyslogIdentifier=grey-rock-block-synchroniser-for-wordfence-and-cloudflare
```

Replace `/usr/local/bin/wp`, `/var/www/html`, `www-data` and the group when the server uses different values.

Example timer file:

`/etc/systemd/system/grey-rock-block-synchroniser-for-wordfence-and-cloudflare.timer`

```ini
[Unit]
Description=Run Grey Rock Block Synchroniser every minute

[Timer]
OnCalendar=*-*-* *:*:00
AccuracySec=1s
RandomizedDelaySec=0
Persistent=true
Unit=grey-rock-block-synchroniser-for-wordfence-and-cloudflare.service

[Install]
WantedBy=timers.target
```

Validate and enable the units:

```bash
sudo systemd-analyze verify \
  /etc/systemd/system/grey-rock-block-synchroniser-for-wordfence-and-cloudflare.service \
  /etc/systemd/system/grey-rock-block-synchroniser-for-wordfence-and-cloudflare.timer

sudo systemctl daemon-reload

sudo systemctl enable --now \
  grey-rock-block-synchroniser-for-wordfence-and-cloudflare.timer
```

Verify operation:

```bash
sudo systemctl list-timers \
  grey-rock-block-synchroniser-for-wordfence-and-cloudflare.timer \
  --all

sudo systemctl status \
  grey-rock-block-synchroniser-for-wordfence-and-cloudflare.timer

sudo journalctl \
  -u grey-rock-block-synchroniser-for-wordfence-and-cloudflare.service \
  --since "10 minutes ago"
```

For a single-site installation, use the same complete service file but replace `sync-network` with `sync-site`.

For one selected site in a multisite network, replace the service's `ExecStart` line with:

```ini
ExecStart=/usr/local/bin/wp --path=/var/www/html --url=https://example.com grey-rock-block-synchroniser-for-wordfence-and-cloudflare sync-site --due --quiet
```

### Traditional cron or hosting control-panel example

A system crontab or hosting control panel can invoke the same deployment-neutral WP-CLI command.

Multisite network:

```cron
* * * * * cd /var/www/html && /usr/local/bin/wp --path=/var/www/html grey-rock-block-synchroniser-for-wordfence-and-cloudflare sync-network --due --quiet
```

Single site:

```cron
* * * * * cd /var/www/html && /usr/local/bin/wp --path=/var/www/html grey-rock-block-synchroniser-for-wordfence-and-cloudflare sync-site --due --quiet
```

Do not configure both systemd and traditional cron for the same installation.

### Optional Docker Compose wrapper

Docker is not required by the plugin. A containerized installation may wrap the same WP-CLI command with Docker Compose.

Example command:

```bash
/usr/bin/docker compose \
  -f /srv/wordpress/compose/docker-compose.yml \
  exec -T wordpress \
  wp grey-rock-block-synchroniser-for-wordfence-and-cloudflare \
  sync-network --due --quiet --allow-root
```

A complete Docker Compose systemd service example is:

```ini
[Unit]
Description=Grey Rock Block Synchroniser for Wordfence and Cloudflare
Documentation=https://github.com/Linus-007/grey-rock-block-synchroniser-for-wordfence-and-cloudflare
Wants=network-online.target
After=network-online.target docker.service
Requires=docker.service
ConditionPathExists=/srv/wordpress/compose/docker-compose.yml

[Service]
Type=oneshot
User=wordpress
Group=wordpress
SupplementaryGroups=docker
WorkingDirectory=/srv/wordpress/compose
ExecStart=/usr/bin/docker compose -f /srv/wordpress/compose/docker-compose.yml exec -T wordpress wp grey-rock-block-synchroniser-for-wordfence-and-cloudflare sync-network --due --quiet --allow-root
TimeoutStartSec=5min
StandardOutput=journal
StandardError=journal
SyslogIdentifier=grey-rock-block-synchroniser-for-wordfence-and-cloudflare
```

Use the same complete timer file shown in the standard systemd example.

Replace the example user, group, Compose path and service name with the values used by the deployment.

### Switching scheduling methods safely

To move from WP-Cron to an external scheduler:

1. Create and test the external command manually.
2. In Network Admin or Site Admin, select **External scheduler**.
3. Save the settings.
4. Confirm that `--due` runs successfully.
5. Enable the system timer or cron job.

To return to WP-Cron:

1. Disable the system timer or remove the cron job.
2. Select **WordPress WP-Cron** in the plugin settings.
3. Select the required interval.
4. Save the settings.
5. Confirm that Grey Rock's synchronization event is scheduled again.

To disable automatic synchronization completely:

1. Disable any external system scheduler.
2. Select **Manual synchronization only**.
3. Save the settings.

### Verifying the saved policy

Display the saved network scheduling policy:

```bash
wp --path=/var/www/html eval '
$options = get_site_option(
  "firewall_sync_network_options",
  []
);

echo "schedule_method="
  . ($options["schedule_method"] ?? "wp_cron")
  . PHP_EOL;

echo "sync_interval="
  . ($options["sync_interval"] ?? "60")
  . PHP_EOL;
'
```

List Grey Rock cron events for a site:

```bash
wp --path=/var/www/html \
  --url=https://example.com \
  cron event list \
  --fields=hook,next_run_relative,recurrence
```

In External scheduler or Manual synchronization only mode, `firewall_sync_cron_event` should be absent. `firewall_sync_cleanup_event` should remain scheduled hourly.

## Testing the configuration

### Validate Saved Cloudflare Configuration

Validation confirms that:

- the API token is accepted;
- the token can access the selected zone or account list;
- the supplied identifiers exist;
- the required read permissions are available.

A successful validation does not prove that an Account IP List Custom Rule exists. Verify the Custom Rule separately in Cloudflare.

### Run Test Block

The test:

1. adds the supplied IP address to Cloudflare;
2. immediately removes it;
3. reports whether both operations succeeded.

Do not use:

- your current public IP address;
- an address already intentionally blocked;
- a production address that must remain blocked.

In Account IP List mode, the plugin will not remove a pre-existing list entry used for testing.

## Multisite operation

| Configuration | Synchronisation | Site cleanup | Site reconciliation | Log |
|---|---:|---:|---:|---|
| Network configuration inherited by a site | Yes, additive | Disabled | Disabled | Per site |
| Site-specific override | Yes | Enabled | Enabled | Per site |
| Single-site installation | Yes | Enabled | Enabled | Per site |

### Inherited network configuration

Each site reads its own Wordfence block list and adds addresses to the shared Cloudflare destination.

An individual site cannot remove entries from an inherited destination.
For a shared Account IP List, network synchronisation checks ownership
across inheriting sites after all of them complete successfully. If a site
fails, is disabled or is not due, Grey Rock skips this reconciliation.
This network operation does not reconcile Zone Access Rules.

### Site-specific configuration

A site-specific override uses its own Cloudflare settings and local ownership records. Cleanup and reconciliation remain available.

## Manual account-list management

When **Account IP List** mode is selected, the settings page provides:

- **Add IP Address**
- **Remove IP Address**

Enter a valid IPv4 or IPv6 address.

A manually added address remains in the configured Cloudflare account list until it is removed manually or by another authorised Cloudflare operation.

Removing an address that is already absent is treated as a successful final state.

The manual controls manage the configured list only. Cloudflare blocks the listed addresses only when a Custom Rule references the list, for example:

    ip.src in $wordfence_hot_blocklist

## Cleanup and retry behaviour

- Failed addresses are retried.
- Automatic retries stop after three failed attempts.
- A successful retry resets the failure count.
- Temporary Wordfence expiration times are recorded.
- Cleanup preserves manual ownership. If Cloudflare confirms that a rule is already absent, Grey Rock can finish local cleanup without sending another deletion request.
- When Wordfence changes the expiry of a synchronised zone block, Grey Rock updates its local timer without creating a new rule.

For automatic expiry and Wordfence withdrawal, Grey Rock checks the
zone, IP address and Cloudflare rule ID against its record of creating the
rule. It leaves independent rules and older rules without proof of ownership
in place, even if they block the same IP. Review these rules in Cloudflare
before removing them manually. Explicit administrator removal is a separate
operation.

## Troubleshooting

### The DDNS domain resolves to no address

Confirm that:

- the value is a hostname rather than a URL;
- the hostname contains no path or port;
- public DNS returns an A or AAAA record;
- the returned address is publicly routable; and
- the WordPress server can use its configured DNS resolver.

Private, loopback, link-local and reserved addresses are intentionally
rejected.

### The displayed address belongs to Cloudflare

The DDNS hostname is probably proxied.

Configure the dedicated DDNS hostname as **DNS only**, then save the
Grey Rock settings and resolve it again.

Do not disable proxying for the public website hostname merely to use
this feature. Use a separate DDNS hostname.

### A trusted address remains blocked

Confirm that:

- **Administrator allow list** is selected;
- **Resolved addresses** contains the expected current address;
- a synchronisation has run since the option was enabled;
- the Cloudflare token can remove entries from the configured
  destination;
- the hostname has not failed resolution for more than 24 hours; and
- another Cloudflare rule, list or security product is not applying an
  unrelated block.

Saving the settings performs the DNS lookup. Cloudflare removal occurs
during synchronisation.

### The administrator address changed

Select **Save settings and resolve now**, confirm the new read-only
address and run synchronisation.

A scheduled synchronisation also refreshes a lookup whose previous
attempt is at least five minutes old. After a successful lookup change,
the previous address is no longer trusted.

### HTTP 401 or 403

Check that:

- the API token was copied completely;
- the correct account or zone is included in the token resources;
- the selected plugin mode matches the token permissions;
- the token has not expired or been revoked.

### HTTP 404

Check:

- Zone ID;
- Account ID;
- List ID;
- account and zone restrictions on the token.

### The Account IP List contains addresses, but traffic is not blocked

Create a Cloudflare Custom Rule using the actual List Name:

```text
ip.src in $wordfence_hot_blocklist
```

The hidden internal List ID is handled automatically and is not used in a Custom Rule expression.

### The list expression is rejected

Correct:

```text
ip.src in $wordfence_hot_blocklist
```

Incorrect because `$` is missing:

```text
ip.src in wordfence_hot_blocklist
```

Incorrect because the name does not match the configured list:

```text
ip.src in $wrong_list_name
```

### Wordfence block data is unavailable

Confirm that the current Wordfence release is installed, active and functioning on the current WordPress site. Older Wordfence releases and removed Wordfence interfaces are not supported.


## External services and privacy

The plugin communicates directly with the Cloudflare API over HTTPS
using the WordPress HTTP API.

It sends the Cloudflare API token for authentication, configured
account or zone identifiers, qualifying public IP addresses, block
reasons and Cloudflare rule or list-item identifiers required for the
requested operation.

When a DDNS domain is configured, the plugin also asks the WordPress
server's configured DNS resolver for A and AAAA records. Grey Rock does
not choose the resolver, update the DNS record or transmit Cloudflare
credentials during the DNS lookup.

The WordPress database stores the DDNS hostname, exact public
addresses, lookup timestamps, status and a safe lookup error message.
These values are used to display lookup state and enforce the local
administrator allow list.

The plugin does not send telemetry or usage analytics to Greyscale
Zone.

The complete external-service, privacy, retention and uninstall
disclosures are maintained in `readme.txt`.

## Historical Audit

The **Historical Audit** page records automatic Wordfence detections, skips and reasons,
confirmed Cloudflare membership, and failed operations separately from the
**Synchronisation Log**, which remains current synchronisation state. Existing
records are retained in that state table; they are not invented retroactively
as historical audit evidence. Site Admin sees the current site only. Network
Admin combines recent records from sites in the current network, with the same
filters and sorting as the existing log (up to 500 records per site).

`blocked:wordfence` covers country policies, request patterns, throttles and
address blocks. These hits do not retain authoritative block type and expiry.
Grey Rock audits them but forwards an address only when a current unexpired
Wordfence IP block authorises it. Permanent blocks require Wordfence's explicit
permanent IP-block state. A throttle does not authorise an edge IP block.
Historical `blocked:waf` evidence continues to use the configured event threshold
and records expiry at its latest qualifying event plus the lookback period.
Cloudflare removal follows the existing cleanup and reconciliation schedules.

A complete Account IP List inventory determines membership. Present entries
refresh attributable local state and expiry without another add operation.
Absent entries require evidence newer than the previous successful handling;
explicit reset watermarks still suppress older evidence. Membership from another
site does not create attribution without matching local request evidence.

Audit records contain public IPs, internal decision reasons, evidence timestamps
and, for individual hits, Wordfence row IDs. URLs, credentials, usernames and
request payloads are not copied. Repeated detections/skips for the same evidence
are deduplicated. Failures and meaningful successful state changes are retained;
unchanged successful confirmations do not create new history. Audit displays one
row per site, IP and exact recorded timestamp, with an event count and distinct
reasons. Original evidence rows are retained without age-based pruning. Expiration, reset,
reconciliation and state deletion do not erase this history. Uninstall removes
it. Audit database failures make synchronisation incomplete.

See [the investigation and verification report](docs/historical-wordfence-investigation.md)
for the qualification policy, production reproduction and test limitations.

## Release building

The repository Makefile is the authoritative interface for validation, version checking, package creation and release tagging. Follow [the release stages and recovery procedure](docs/release-system-repair.md), including authenticated immutable-artifact verification before SVN publication.

Validate the repository:

    make validate

Build and verify the release ZIP:

    make release VERSION=x.y.z

Create and push the annotated release tag only after the release build succeeds:

    make tag-release VERSION=x.y.z

The generated release file is:

    dist/grey-rock-block-synchroniser-for-wordfence-and-cloudflare.zip

## Changelog

### 1.3.24
- Automatic zone cleanup now checks the Cloudflare rule ID before deletion.
- Refresh expiry dates when Wordfence extends, shortens or makes a block permanent.
- Keep AbuseIPDB evidence queued after authentication failures and resume large queue scans.
- Preserve the daily reporting deadline when settings change.
- Verify block and ownership tables during migration and retry failed legacy updates.
- Reduce repeated Cloudflare list lookups during consecutive removals.
- Limit immediate AbuseIPDB dispatches, record daily failures without request data and keep pending evidence available for retry.
- Update release checks for the December PHP security fixes.
- Older Cloudflare zone rules without recorded ownership may remain after expiry. Review them before manual removal.

### 1.3.23
- Correct GitHub release workflow authentication for WP-CLI version resolution.
- Add regression coverage requiring GitHub API credentials at every CI integration entry point.
- Preserve WordPress 7.2 compatibility and existing plugin runtime behaviour.

### 1.3.22
- Verified compatibility with WordPress 7.2 and Wordfence 9.2.1 using the disposable integration suite.
- Completed 180 real MariaDB/InnoDB concurrency scenarios successfully.
- Updated compatibility metadata without changing plugin runtime behaviour.

### 1.3.21
- Disable Cloudflare API HTTP redirects to protect authorization credentials.
- Retire the resolved PHP CVE exception while preserving patched-runtime enforcement and historical evidence.
- Correct historical Wordfence audit regression tests and improve integration-test output handling.


### 1.3.20
- Published Patchstack vulnerability disclosure instructions for security researchers.
- Documentation-only release; no plugin runtime changes.

### 1.3.19
- Prevent stored Cloudflare API tokens from being populated into administration-page password fields.
- Preserve existing Cloudflare credentials when the token field is left blank.
- Preserve separate network and site credential ownership when replacing credentials.
- Extend regression coverage for credential retention, replacement and multisite isolation.

### 1.3.18
- Fixed AbuseIPDB classification of known malicious user agents.
- Reconciled duplicate reporting incidents independently of API dispatch availability.
- Improved AbuseIPDB reporting status visibility in the synchronisation and audit logs.
- Moved optional AbuseIPDB settings below the primary plugin settings.
- Added regression tests for malicious-user-agent classification and duplicate reporting.

### 1.3.17
- Added optional outbound AbuseIPDB reporting, conservative source evidence classification, durable deduplication, daily bulk submissions, accepted-report columns and Ko-fi support.

### 1.3.16
- Group Historical Audit by site, IP and exact recorded timestamp with event counts and preserved outcomes; retain original historical evidence.
- Configure fenced InnoDB transactions for Oracle MySQL and MariaDB, preserving lease ownership, rollback and fail-closed admission.

### 1.3.15
- Suppress repeated Historical Audit success confirmations for unchanged Cloudflare membership while continuing to refresh local synchronization timestamps.
- Retain audit events for membership additions, material reason or expiry changes, newly acquired Wordfence ownership, failure recovery and genuine failures; preserve existing audit history and fail-closed persistence.
- Add focused regression coverage for repeated confirmations, state transitions, error handling and independent multisite state.

### 1.3.14
- Bound historical database result pages and audit buffering, aggregate WAF count/latest time per IP, and use WordPress domain/path routing to separate catalogued same-host subsites.
- Read and audit both Wordfence historical block event types while requiring current IP-block authority for plugin-block hits and preserving authoritative expiry.
- Reconcile confirmed account-list membership with local state and expiry, preserve resets and prevent stale historical evidence from recreating removed membership.
- Add separate site-scoped historical audit storage and administration views, with bounded retention and fail-closed persistence.
- Exclude Wordfence throttles from IP-block forwarding, repair network-active path detection and cold-cache reset configuration reads, and add Wordfence 9.0.2, multisite and MariaDB regression coverage.

### 1.3.13
- Updated release metadata and README version badge. Retained the source-bound CVE exception record; no new runtime fix is claimed.

### 1.3.12
- Removed unsupported PHP 8.1 compatibility claims and updated the release metadata.

### 1.3.11
- Corrected disposable WordPress installation diagnostics and strict-typed integration fixture loading; updated release metadata.

### 1.3.10
- Fixed historical Wordfence WAF evidence being suppressed by a successful synchronization timestamp, which could cause still-valid Wordfence-owned blocks to be removed from Cloudflare during ownership reconciliation.
- Preserved explicit reset-watermark behavior so intentionally cleared evidence remains suppressed while current historical evidence continues to represent Wordfence desired state.
- Expanded historical-evidence regression coverage and renamed the regression test to reflect its current purpose.

### 1.3.9
- Fixed permanent synchronization records being stored with a zero-date expiration instead of SQL NULL, which could cause successful permanent blocks to disappear from the Synchronisation Log during cleanup.
- Added explicit handling for synchronization-log database write failures so Cloudflare success is not reported as a complete synchronization when local state could not be recorded.
- Added regression and WordPress/MariaDB integration coverage for permanent synchronization persistence.

### 1.3.8
- Fixed synchronization of permanent manual Wordfence IP blocks and added ownership tracking so Grey Rock can distinguish Wordfence-managed, manually managed and shared-network blocks.
- Removed Cloudflare blocks when the corresponding Wordfence block is removed, while preserving the block when another legitimate site or manual owner still requires it.
- Fixed Sync Now, Run Cleanup Now and Run Reconciliation Now buttons being incorrectly disabled when WP-Cron scheduling is selected.
- Added persistent Last Sync Status and Last Sync Error reporting so scheduled WP-Cron failures remain visible after the cron request ends.
- Preserved DDNS trusted-address removal and added regression, integration and live Cloudflare coverage for the new ownership and removal behavior.
- Updated the security workflow to upgrade Semgrep before scanning and to include untracked source files in pre-release SAST coverage.

### 1.3.7
- Fixed multisite attribution for active Wordfence automatic and rate-limit blocks.
- Active network-wide Wordfence blocks are logged only for the site with matching request evidence while Cloudflare enforcement remains network-wide.
- Added regression coverage for active-block multisite attribution.


### 1.3.6

- Added sortable Synchronisation Log columns for Site, IP Address, Reason and Recorded time in Network Admin, with IP Address, Reason and Recorded sorting in Site Admin.
- Added Network Admin filtering by site, IP address, reason and recorded-date range, with equivalent IP, reason and date filtering for individual site logs.
- Added Reset controls that restore the default unfiltered view and newest-record-first ordering.
- Corrected IP-address sorting so IPv4 and IPv6 addresses are ordered by address value rather than lexical text order.
- Added regression coverage for Synchronisation Log sorting, filtering, reset behavior and IP-address ordering.

### 1.3.5

- Added contextual success and error feedback beside administrative action buttons while retaining the standard WordPress top-of-page notices.
- Corrected the Cloudflare Validate and Test controls so their form ownership is preserved when the administration JavaScript relocates them for presentation.
- Added responsive inline WordPress notice presentation with status and alert semantics for clearer and more accessible action feedback.
- Added mandatory regression coverage for contextual feedback, action-to-message correlation and relocated Cloudflare controls.

### 1.3.4

- Fixed multisite historical Wordfence WAF attribution so shared
  `wfHits` events match only the exact home or site hostname attacked.
- Added evidence-aware recidivism so stale Wordfence events cannot
  recreate a removed Cloudflare Account IP List entry, while genuinely
  newer qualifying activity can restore it.
- Added optional stale-local-record cleanup for Account IP List mode
  through `purge_local_records_missing_in_cloudflare`, disabled by
  default.
- Added reset-watermark protection and fail-closed reconciliation so
  destructive cleanup requires a retained evidence boundary and a
  complete applicable synchronization evaluation.
- Hardened Cloudflare inventory handling to distinguish a proven empty
  list from a failed or incomplete inventory read.
- Canonicalized equivalent IPv4-mapped IPv6 forms to their embedded IPv4
  identity consistently on PHP 8.1 through 8.4 while preserving the
  existing denial policy for private and special-use embedded addresses.
- Expanded regression coverage for multisite attribution, shared-list
  behavior, recidivism, reset capacity, ordering and retention, expiry
  cleanup, Cloudflare inventory failures, Wordfence 9 interfaces and
  cross-PHP mapped-address behavior.

### 1.3.3

- Restored current active-block synchronisation with Wordfence 9.0.0
  by using `wfBlock::ipBlocks(true)` and the current `wfBlock` object
  interface.
- Resolved the historical Wordfence `wfHits` table through
  `wfDB::networkTable('wfHits')` so Wordfence controls the network
  prefix and table-name case.
- Changed Wordfence compatibility policy to support only the current
  Wordfence release and to fail synchronisation when required current
  interfaces are unavailable.
- Added a Wordfence 9 compatibility regression test to the mandatory
  `make validate` release gate.
- Updated Semgrep to 1.172.0.
- Updated WordPress Coding Standards to 3.4.1 and PHP_CodeSniffer to
  3.13.6, including their required current compatible dependencies.
- Remediated the two high-severity development-tool dependency
  advisories reported by GitHub Dependabot.

### 1.3.1

- Added an optional DNS-resolved administrator allow list for existing
  DDNS hostnames.
- Added read-only public A and AAAA lookup results in Site Admin and
  Network Admin.
- Excluded trusted addresses from current and historical Wordfence
  synchronisation candidates.
- Added automatic removal of trusted addresses from Account IP Lists
  and Zone Access Rules.
- Added local synchronisation-record cleanup after Cloudflare confirms
  removal.
- Added five-minute lookup refresh control and a 24-hour temporary DNS
  failure grace period.
- Added exact IPv6 handling without automatic `/64` expansion.
- Added multisite shared-configuration handling, live Cloudflare
  automatic-removal testing and complete user documentation.

### 1.2.2

- Corrected Synchronisation Log table rendering when stored records and pagination were present.
- Standardised Site Admin and Network Admin log menu labels and page headings.
- Confirmed that Site Admin logs remain site-specific when network configuration is inherited.
- Retained the combined Network Admin log across all sites.
- Updated Cloudflare list-permission terminology and dashboard navigation.
- Added step-by-step Cloudflare list, API token, Custom Rule and verification instructions.
- Added a static regression test for log rendering, naming, scope and documentation.

### 1.2.1

- Corrected GitHub release automation to use the authoritative plugin entry point and Makefile release process.
- Added continuous integration across PHP 8.1, 8.2, 8.3 and 8.4.
- Corrected repository documentation for the plugin directory, main plugin file and release process.
- Updated the security policy to identify 1.2.x as the supported release series.
- Updated release commands so the release ZIP is built and verified before a release tag is created.
- Made no changes to synchronisation, Wordfence or Cloudflare runtime behaviour.

### 1.2.0

- Hardened synchronization locking with unique ownership tokens, atomic stale-lock replacement and owner-only release.
- Centralized publicly routable IPv4 and IPv6 validation across Wordfence, administration and Cloudflare operations.
- Centralized validation and normalization for Cloudflare API tokens and resource identifiers.
- Unified Cloudflare JSON parsing and required valid success envelopes, result structures and pagination data.
- Corrected current-block retrieval so HTTP and response-shape failures fail closed.
- Limited Cloudflare response bodies to 1 MiB before decoding.
- Centralized Cloudflare HTTP transport policy with TLS verification, timeout, redirect and unsafe-URL controls.
- Normalized and length-limited Cloudflare comments, access-rule notes and synchronization-log reasons.
- Audited administrative actions for capabilities, nonces, sanitized request input and safe redirects.

### 1.1.12

- Added an every-minute synchronization interval.
- Added WordPress WP-Cron, external scheduler and manual-only scheduling modes.
- Added plugin-specific WP-CLI commands for due and forced site or network synchronization.
- Added synchronization due-time enforcement and overlap locking.
- Separated hourly cleanup maintenance from the synchronization interval.
- Centralized multisite network synchronization for the GUI and WP-CLI.
- Updated scheduling, WP-CLI and multisite documentation.

## Contributing

Please:

- use British English for user-facing text and documentation;
- never store or log Cloudflare API tokens;
- validate PHP syntax and repository whitespace;
- document changes affecting Cloudflare permissions or configuration.

## Licence

GPLv2.

## Disclaimer

This software is supplied without warranty. Test it in a non-production environment before relying on it for production security controls.

## Security support policy

PHP 8.2 is the minimum supported branch. Security support requires the
latest stable patch of an upstream
security-maintained, reviewed branch with no known unresolved applicable
vulnerability. The reviewed 2026-12-17 policy covers PHP 8.2–8.5 and requires
review by 2026-12-31; CI resolves and checks every branch, including exact PHP
patches in WordPress and WP-CLI. Configured CI coverage is not completed testing.
WordPress 7.0 is the technical minimum; security support targets current stable
WordPress with security fixes and current stable Wordfence, verified at test time.
Older and future versions are not automatically certified by minimum metadata.

Atomic local fencing requires InnoDB lease and protected-state tables on the
same transactional connection. Protected transactions serialize against lease
replacement using InnoDB row locks. Strict commit-before-lease-expiration is not
guaranteed. External Cloudflare HTTP operations are not atomically rolled back
with local transactions. Cloudflare compatibility assumes the documented v4 API;
plans, permissions, limits and API changes can affect behavior.

Optional layers, not mandatory plugin dependencies: Cloudflare Zero Trust Access
and MFA for administration (test AJAX, REST, WP-CLI and authentication flows),
Tunnel to reduce origin exposure, One/WARP for authorized administrators, WAF,
secure TLS and Wordfence. Prefer free tiers where suitable.

See [the support and evidence policy](docs/task15-security-support.md) for lifecycle sources, coverage and release limitations.

The December 2026 release checks require at least PHP 8.2.37, 8.3.38,
8.4.29 or 8.5.14 on the corresponding reviewed branch. Use the latest
stable security update for your branch. Check your hosting provider's
security notices if it backports fixes. PHP 8.6 is outside this release
matrix. See https://www.php.net/archive/2026.php for upstream notices.

## Optional AbuseIPDB reporting

Saving synchronisation settings preserves the next daily reporting deadline.
Deactivating the plugin clears the daily event.

Configure reporting on the existing settings page. The stored key is never
rendered in HTML. Leave its input blank to retain it; use Remove stored key to
clear it. Network keys are not copied into independent site overrides.

Only source incidents followed by confirmed membership of the effective
Cloudflare destination are eligible. Pending reports recheck current membership
and the resolved destination at dispatch; absent, busy or unresolved destinations
retain pending evidence until a later eligible attempt or expiry. Reporting failures do not change enforcement.
No Cloudflare Security Events, WAF logs or AbuseIPDB intelligence are read.

The classifier consumes active `wfBlock::reason`, `type` and `blockedTime`, and
site-attributed historical `wfHits.actionDescription`, `id` and `ctime` already
read by Grey Rock. The reviewed Wordfence 9.0.2 source assigns WAF rule descriptions
to historical WAF events. Its block constants identify excessive login failures
and crawler request limits. These support the following conservative mapping:

| Explicit evidence | AbuseIPDB category |
| --- | --- |
| SQL injection rule description | 16 |
| Excessive login failures identifier | 18 |
| Crawler request-per-minute limit identifier | 19 |
| Explicit remote code execution, file inclusion, directory traversal, cross-site scripting, vulnerability probing or web application exploitation | 21 |
| Explicit web spam | 10 |
| Explicit blog or comment spam | 12 |

Manual reasons can also explicitly describe brute-force authentication attacks
or abusive automated crawling. Manual reporting is off by default, including
Wordfence manual IP blocks. Cloudflare manual blocks still work without a
reportable reason. No category is inferred from generic WAF blocks, 404s, countries,
invalid usernames, blank agents, banned URLs, global/human rate policies,
Security Network reputation, missing reasons or ambiguous/negated descriptions.
Unsupported or translated descriptions are conservatively skipped.

Only IP, category, source time and a fixed classification description are sent;
raw evidence, usernames and URLs remain local. Historical audit summaries never
authorize reporting. Existing audit aggregation is preserved, with Reported
showing accepted linked incident counts for the displayed group; it does not
claim that every event or every past occurrence of that IP was reported.

Immediate mode starts up to 10 requests per dispatch and stops claiming
new work after 20 seconds. An ongoing request may finish later. Provider
limits, uncertain responses and worker failures can stop dispatch earlier.
Each claim examines up to 24 pages of 500 candidates. When that scan limit
is reached, the next scan resumes from the saved position. Unselected
evidence remains queued. HTTP 401 and 403 keep evidence pending and pause
both modes for the affected key for at least 15 minutes. A changed API key
does not inherit the previous key's evidence.
Daily maintenance processes immediate backlog, or makes one bulk attempt per key
per rolling 24 hours. Bulk CSV contains at most 9,999 distinct IPs plus the header
and stays below 8 MB. Pending evidence expires 30 days after its original source
time. Expiry never refreshes on repeated synchronization. Failed/rejected reports
are not accepted. A transport failure, malformed success, server failure or crash
after claim leaves an uncertain receipt that is not automatically replayed.
Definitive 429 responses defer pending work using Retry-After/reset information.
An installation-wide IP cooldown enforces at least 15 minutes between attempts.
API keys for the same AbuseIPDB account used in separate installations cannot be
coordinated locally; provider restrictions still apply.

Receipts and pending records use shared InnoDB tables with the existing fenced
transactions and a global reporting lease. Mode changes do not reset incident
identity. Origin-site configuration signatures prevent pending evidence from
being sent for a changed or disabled destination. Changing an API key retains
old pending evidence until expiry, but does not transfer it to another credential.
The 30-day submission window is not a storage limit. Receipt rows, associations
and per-address cooldown records can accumulate until uninstall. Uninstall
removes the outbox, incident receipts and stored credentials.

On multisite, process WordPress cron events for every independently configured
site. Grey Rock registers its daily reporting callback in the current site
context. The callback only considers destinations with the same reporting key
and mode. Running the network synchronisation command alone does not run each
site's daily reporting event.

API limits are displayed separately for individual and bulk endpoints from normal
reporting response headers, with observation timestamps. Missing headers display
Unavailable. There are no quota polls or configurable budgets.

[AbuseIPDB API documentation](https://docs.abuseipdb.com/) and
[bulk CSV requirements](https://www.abuseipdb.com/bulk-report).
[Support Development](https://ko-fi.com/greyscalezone).
