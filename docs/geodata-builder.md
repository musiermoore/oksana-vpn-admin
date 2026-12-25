# Geodata builder

The Network → Geodata page separates ordinary external DAT URLs from
managed sets. Existing sources and configurations remain unchanged.

## Configure and build

1. Create a set, optionally apply the Oksana preset (from `resources/geodata`).
2. Select RoscomVPN and/or V2Fly sources. Load their available categories and
   select specific names; a blank selection includes all. RoscomVPN wins
   inherited name collisions. Sources are fixed to an allowlisted GitHub
   release registry, not arbitrary URLs.
3. Add GeoSite and GeoIP categories. The category name becomes
   `geosite:<name>` or `geoip:<name>`. GeoSite supports hostnames,
   `domain:`, `full:`, `keyword:`, and `regexp:`; GeoIP accepts IPv4/IPv6
   CIDRs. Use `include:<name>` to reuse an inherited or custom category
   of the same kind. Include cycles, unknown tags, collisions with base
   categories, and inverse GeoIP flattening are rejected. Comments start
   with `#`. Existing upstream messages (including attributes) are preserved.
4. Save, then build. The compiler verifies GitHub release SHA-256 and size,
   produces deterministic protobuf DATs and runs Xray's configuration test
   through every included category before recording a version. The preview
   compares categories, counts and hashes to the published version. No
   real VPN connection is opened by this validation.
5. The opt-in daily rebuild (`geodata:build`, scheduled at 04:15) generates
   drafts only. Publishing or restoring a version is an explicit action.
   A failed build never replaces the published version.

## Publication

A checked publication consent is required: downloaded datasets and
personal category contents will be publicly available to any client with
the versioned asset URLs. Verify upstream redistribution rights before
publishing; RoscomVPN GeoIP does not currently declare a repository license.
MIT sources: [RoscomVPN GeoSite](https://github.com/hydraponique/roscomvpn-geosite/blob/master/LICENSE),
[V2Fly domain-list-community](https://github.com/v2fly/domain-list-community/blob/master/LICENSE).
[RoscomVPN GeoIP](https://github.com/hydraponique/roscomvpn-geoip) and
[V2Fly GeoIP](https://github.com/v2fly/geoip) aggregate third-party datasets;
respect their attribution and redistribution conditions. The V2Fly country IP
source is CC BY-SA 4.0 with DB-IP Lite data (CC BY 4.0, https://db-ip.com/);
its current DAT release requires the bounded 32 MiB download allowance.

First publication creates one ordinary Xray geodata resource; all later
publications/rollbacks update that resource, preserving assignments.
Select it in a JSON configuration's fallback/client-specific GeoData dropdown
or external subscription. Managed sources are never implicitly chosen as the legacy probe fallback; explicit selection is required. A removed category may invalidate an existing rule:
check the version diff before publishing. Previously published version URLs
remain immutable, so old clients continue to load the previous files even
after a rollback. Unpublished drafts are not publicly downloadable.

Version data is stored privately in the shared storage directory
`storage/app/geodata-builder/<builder-id>/<version-hash>/` (backup alongside
the database). The URL is formed from APP_URL and the download route; ensure
APP_URL is publicly reachable over HTTPS before production publication.
There is no need to change the client's updater or build a separate
GitHub repository. The Python prototype remains a separate local project;
the admin compiler uses the existing PHP and Xray runtimes without Python.

## Oksana Universal: two routing modes, one dataset

Prepare a validated, unpublished draft (does not overwrite an existing
definition of the same name):

```bash
docker compose exec app php artisan geodata:prepare-oksana
```

All inherited categories remain available; the custom lists are:

| Category | Purpose |
| --- | --- |
| `geosite:oksana-social` | Social networks and messengers |
| `geosite:oksana-ai`, `geosite:oksana-dev`, `geosite:oksana-media`, `geosite:oksana-tools` | Optional individual service groups |
| `geosite:oksana-all` | Union of the five service groups above |
| `geoip:oksana-telegram` | Telegram IP ranges |
| `geosite:oksana-direct` | RoscomVPN private names and domestic domains |
| `geoip:oksana-direct` | RoscomVPN private and domestic IP ranges |

Select the same published resource in both profiles. Suggested route order
(the `social-vpn` group/tag and final proxy tag are examples; choose the
profile’s actual outbound/balancer):

**Split, services through VPN:** private domain and private IP → direct;
`geosite:oksana-all` (or just chosen groups) → VPN;
`geoip:oksana-telegram` → VPN; remaining TCP/UDP → direct.

**Nearly all through VPN:** private domain and private IP → direct;
explicit service groups and Telegram IP → VPN (needed before direct
exceptions if any lists overlap);
`geosite:oksana-direct` → direct; `geoip:oksana-direct` → direct;
remaining TCP/UDP → VPN. Each domain/IP condition is a separate rule.
Use the inherited `geosite:whitelist`, `geoip:whitelist` only if you explicitly
want their additional bypasses; they intentionally are not part of the
direct aggregate. Ad-block categories remain optional. No UDP-wide rule
is added to the split profile. A GeoIP rule matches literal addresses with
AsIs; test the configured DNS/domain strategy before relying on IP matching
for hostnames. Do not select the same outbound for local loopback services.

## Private test profile

`php artisan geodata:private-social-test <source-id> <user-id> --type=app`
builds a draft of Oksana Universal and creates an inactive-geodata resource
with signed, expiring 7-day asset links only for the new private profile.
It copies the source configuration's infrastructure and outbound groups but
creates a fresh routing resource, removes client-specific overrides, uses
Oksana category tags exclusively, and attaches the new configuration to
one token-required JSON subscription and one user. It never publishes the
draft, never modifies the original configuration, and does not add a blanket
UDP rule. It rejects a duplicate test profile instead of replacing it.

The profile is omitted from all other accounts (including the monitoring
account). The asset endpoint verifies the signature, grant expiry and private
profile assignment; disabling the profile or changing assignments revokes
access. The test data source is inactive in the general picker and guarded
against ordinary source editing. A signed URL alone is a bearer capability:
do not share it. The draft's public download endpoint remains unavailable.
The profile automatically drops out of subscription delivery after seven days.

## INCY compatibility and subscription-wide geodata

INCY accepts full Xray JSON and loads its geo files from an imported routing
profile rather than reliably fetching `geodata.assets` before Xray starts.
Subscription types expose **Геоданные для INCY** in the response headers
section. By default the server automatically sends `routing: incy://routing/add/<base64>`
when the delivered JSON references a single trusted pair of GeoIP/GeoSite
assets. An explicitly selected active public geodata source sends this same
header to every INCY recipient of the subscription (JSON and URI/base64).
Other applications retain their original per-config JSON and headers. INCY
activates the new routing profile after downloading its DAT files; this can
change the application's global routing for URI profiles. The administrator
must choose a set containing the geo categories needed by its legacy configs.
Private draft grants cannot be selected as shared subscription resources.

The header includes a stable `Name`, both HTTPS URLs, a monotonic
`LastUpdated` revision cached by subscription/account and asset-pair hash,
and a 24h `routing-geo-update-interval`. It takes precedence over any
manually configured conflicting routing/autorouting header for INCY only.
Responses containing a generated routing header are private/no-store.
An explicit shared source overrides legacy per-profile asset URLs in INCY
output (conflicting core cron metadata is removed so it cannot restore another pair;
matching per-profile asset metadata is preserved),
without rewriting their DNS, routing, balancers or outbounds. Managed custom
profiles with a different dataset instead expand their `geosite:` and
`geoip:` into exact explicit domain matchers and CIDRs. In automatic mode,
if different pairs occur, managed profiles are also expanded, and a
remaining unambiguous registered pair may still receive a header. Otherwise
no incompatible global asset set is forced on the user. An account's
private grant can supply its own automatic header only after owner/expiry/
signature verification, never another account or the global selector.

Only published versions or a valid signed owner-bound test grant may supply
managed data. Expansion handles DNS domain/IP lists and preserves ordinary
rule conditions. If a necessary file/category or reference cannot be safely
expanded (e.g. inverted IPs, attribute filters), return HTTP 503 rather than
silently dropping rules. Limits: 32 MiB per DAT, 100,000 expanded matchers
and 32 MiB serialized JSON. Private test profiles expire as before.
