# Runtime support and release evidence

Current release execution and recovery instructions: [release-system-repair.md](release-system-repair.md). Historical execution results below do not certify the current candidate.

Grey Rock requires PHP 8.2 or later for installation. The reviewed release
matrix covers PHP 8.2 through 8.5. See `security/php-support.json` for the
minimum security updates and branch deadlines. The 17 December 2026 review
is due for renewal by 31 December 2026. Review the upstream lifecycle before
changing the matrix. CI resolves the latest stable patch on each reviewed
branch and requires exact runtime matches. An expired policy or failed
lookup blocks validation.

PHP has fixed CVE-2026-115560 upstream. Grey Rock retains the original
assessment and approval for audit purposes. The release process no longer
uses that exception. Administrators should check their installed PHP build
with their hosting provider.

The reusable integration workflow schedules all reviewed maintained branches,
covering PHP 8.2 through 8.5. Each job checks the PHP version in WordPress
and WP-CLI before testing. An image that lags the resolved release fails
the check. The hosted workflow results for the exact commit establish
which checks passed.

WordPress 7.0 remains the technical minimum. Official security support targets
the latest stable WordPress with current security fixes, resolved at test time;
older branches and future stable releases are not automatically certified by
a numeric minimum comparison. Review WordPress advisories before release. The
current stable Wordfence from WordPress.org is the compatibility target; validate
its block API with the harness rather than preserving a forever-current version
claim. Plugin, WordPress, PHP and Wordfence minimums must all be met. Composer
requirements here are development tooling, not mandatory production dependencies.
WordPress hosting recommendations currently favor PHP 8.3+ and MariaDB 10.11+;
they are distinct from this plugin's technical minimum.

Atomic local fencing requires transactional InnoDB for all protected state and
lease tables, on the same supported database/connection. Unsupported engines or
unverifiable transaction state fail closed. Protected transactions serialize
against lease replacement using InnoDB row locks. Strict commit before lease
expiration is **not guaranteed**: a transaction admitted under the lease can
retain its locks beyond the deadline. External Cloudflare HTTP operations are
not atomically rolled back with local database transactions. Unknown remote
outcomes retain pending receipts and require reconciliation.

Cloudflare compatibility assumes the documented v4 API, endpoint schemas,
permissions, pagination and asynchronous operation semantics used by Client.php.
Account plans, rate limits and API changes can affect availability. Mock and
local tests do not verify live account permissions or remote behavior. No live
Cloudflare operation is part of this task.

## Evidence and trust boundary

security/release-gates.json is an inventory, never execution proof. The checker
ignores claimed verified status. It requires GitHub's authenticated API to report
successful mandatory jobs and actual control steps from the same release run,
attempt and exact clean source revision. It rejects missing, duplicate, skipped,
failed, partial or mismatched jobs. The local independent atomic oracle also
runs; it cannot replace the dedicated real InnoDB control. That job requires
180 unique scenarios across 18 paths, zero failures, and successful Compose
cleanup. Gitleaks must run its full-history and current-tree command; a positive
control alone is insufficient. Every reviewed PHP branch must complete.

Release build and publication depend on both reusable integration and security
workflows. The existing producer digest/receipt checks bind the validated ZIP to
that revision. No manually supplied evidence file can unlock local publication;
without independent current-run evidence it remains blocked. Repository admins,
GitHub runners, and reviewed workflow code are trusted. Protect workflow/script
changes and require review; this mechanism cannot defend against an administrator
rewriting or disabling the controls. Check the current workflow run for the result of each required job.

## Optional defense in depth

These are not mandatory plugin dependencies. Prefer free tiers where suitable;
confirm current plan limits before adoption. Protect administrative access with
Cloudflare Zero Trust Access and MFA, carefully testing admin AJAX, REST API,
WP-CLI, login callbacks and authentication flows before enforcement. Avoid broad
bypasses that expose administration. Cloudflare Tunnel can reduce public origin
exposure; Cloudflare One/WARP may suit authorized administrator access. Cloudflare
WAF, secure TLS with origin certificate verification, and Wordfence provide
complementary layers. None supplies database transaction atomicity.

Sources reviewed 2026-10-24:
- https://www.php.net/supported-versions.php
- https://www.php.net/releases/
- https://wordpress.org/about/requirements/
- https://wordpress.org/about/security/
- https://wordpress.org/plugins/wordfence/
- https://developers.cloudflare.com/fundamentals/api/

The December 2026 release checks require at least PHP 8.2.37, 8.3.38,
8.4.29 or 8.5.14 on the corresponding reviewed branch. Use the latest
stable security update for your branch. Check your hosting provider's
security notices if it backports fixes. PHP 8.6 is outside this release
matrix. See https://www.php.net/archive/2026.php for upstream notices.
