# Subscription Flow

Current for code as of `2026-07-23`.

This document is the compact source of truth for subscription behavior: mini-app purchase, activation, billing transactions, config reconciliation, and `/connect` output.

## 1. Core Rules

- Access is determined by `User::hasActiveAccess()`.
- Active access requires an active subscription and, per current agent rules, a non-negative balance.
- Money movement source: `transactions`.
- Subscription periods: `user_subscriptions`.
- Renewal price source: active `PaymentPeriod`.

Key files:

- [app/Models/User.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/app/Models/User.php)
- [app/Models/UserSubscription.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/app/Models/UserSubscription.php)
- [app/Services/SubscriptionService.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/app/Services/SubscriptionService.php)
- [app/Console/Commands/DisableConfigsOfOverdueDebtorsCommand.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/app/Console/Commands/DisableConfigsOfOverdueDebtorsCommand.php)

### Canonical expiry and manual administrative grant

`user_subscriptions` is authoritative for both active access (inclusive start/end dates) and the displayed expiry (end of day of the latest period). The response key `subscription_expires_at` remains unchanged, but is computed rather than read from the users table. The legacy column is retained and automatically mirrored during the transition for rollback compatibility; it cannot be edited in the user form. Both the Laravel and separate Go API use periods for access and expiry. No migration copies unverified legacy dates into access periods.

Administrators can grant 1–3650 days via `/subscriptions/create` with no transaction or balance change. A grant starts today for an expired/missing subscription, or on the day after the last current/future period. Dates are inclusive; source `admin` and the granting administrator ID are recorded. Planned periods appear separately. Date edits reject overlapping periods and both operations reconcile config access and provision missing default configs for active users.

## 2. Subscription Entry Points

Main scenarios:

1. Trial subscription.
2. Paid package with immediate activation from balance.
3. Paid package through external payment and approval.
4. Gift code activation.
5. Automatic renewal from balance.
6. Free giveaway prize activation.

## 3. Trial

Flow:

1. Mini-app calls `POST /telegram-app/payments/subscriptions` with `month=0`.
2. [ApiTransactionService](/Users/alexandersustavov/projects/home/wireguard-vpn-app/app/Services/Api/ApiTransactionService.php) calls `SubscriptionService::activateTrialForUser()`.
3. The app creates an approved `subscription` transaction with `amount=0`.
4. The app creates `user_subscriptions.source=trial`.
5. The app updates `users.subscription_expires_at`.
6. Post-activation explicitly dispatches `DispatchDefaultConfigsForUserJob` and `configs:disable-overdue-debtors {user_id}`.

Rules:

- Trial does not pass through `TransactionApproved`, so post-activation work must run explicitly.
- Trial is available only when the user has no previous subscriptions.

## 4. Paid Immediate Activation

Scenario: the user chooses a paid package and already has enough balance.

Flow:

1. Mini-app calls `POST /telegram-app/payments/subscriptions`.
2. `ApiTransactionService::purchaseSubscription()` builds a quote through `SubscriptionService::buildPurchaseQuote()`.
3. If `deposit_amount <= 0`, `SubscriptionService::activatePackageForUser()` runs.
4. The app creates a subscription period.
5. The app creates an approved negative `subscription` transaction.
6. The app updates `subscription_expires_at`.
7. If `referrer_id` exists, the first qualifying purchase schedules referral rewards: bonus days for the invited user after confirmation delay, and discount percent for the referrer.

Rules:

- New subscription start date must not move into the past.
- Start date is resolved by `SubscriptionService::resolveNextSubscriptionStartDate()`.

### Promo codes at checkout

- Admins manage campaigns and view redemption history at `/promo-codes`. Each campaign grants one benefit and supports an inclusive start and end date in the application timezone. A blank date leaves that boundary open. Disabling or archiving a campaign prevents new checkouts with the code.
- Customers can apply one case-insensitive code to a 1, 3, 6, or 12-month personal purchase. A code can be limited to one redemption per customer or enabled on every checkout. A new-customer campaign requires either no subscription history or trial-only history.
- An immediate discount reduces the subscription charge after package and referral discounts. An optional fixed or percentage discount can reduce the price to zero. A deposit gift offsets the amount due at checkout and any surplus stays on the customer's balance. A cashback gift credits the balance after the purchase without reducing the amount due. A days gift extends the purchased period.
- The preview endpoint only calculates the offer. Checkout reserves the offer and records its terms. Successful balance checkout or payment approval completes the redemption and grants the benefit in the same database transaction as subscription activation. Pending reservations hold the single use until completion or cancellation. An abandoned payment becomes retryable when the provider cancels it.
- A pending checkout retains its original terms if the campaign is later changed, disabled, archived, or expires. Duplicate payment approvals do not grant another benefit. Trial, gift-code checkout, and automatic renewal continue through their existing flows.

## 5. External Payment And Approval

Scenario: the user chooses a paid package and balance is not enough.

Flow:

1. `ApiTransactionService::purchaseSubscription()` creates a pending `deposit` transaction.
2. The app creates an invoice and YooKassa payment.
3. After payment confirmation, the transaction becomes approved.
4. `TransactionCrudService::approve()` dispatches `TransactionApproved`.
5. `ActivateSubscriptionAfterTransactionApproval` activates the package or performs renewal when applicable, schedules qualifying referral rewards, dispatches `DispatchDefaultConfigsForUserJob`, and queues `ReconcileUserAccessStateJob`.
6. `ReconcileUserAccessStateJob` runs `configs:disable-overdue-debtors {user_id}`.
7. Every payment webhook is stored in `payment_webhook_logs` with payload, invoice/transaction link, and final processing status.
8. Saved webhooks can be replayed through the internal API.

Key files:

- [app/Services/Crud/TransactionCrudService.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/app/Services/Crud/TransactionCrudService.php)
- [app/Events/TransactionApproved.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/app/Events/TransactionApproved.php)
- [app/Listeners/ActivateSubscriptionAfterTransactionApproval.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/app/Listeners/ActivateSubscriptionAfterTransactionApproval.php)

## 6. Gift Codes

Purchase flow:

1. User buys a gift package.
2. If balance is enough, the code is issued immediately.
3. Otherwise the app creates a pending deposit and uses the normal approval flow.

Activation flow:

1. Mini-app accepts a code.
2. `SubscriptionCodeService::activateForUser()` validates it.
3. `SubscriptionService::activateGiftCodeForUser()` creates the subscription.
4. If `referrer_id` exists, first qualifying activation can schedule referral rewards.
5. If access is active after activation, `DispatchDefaultConfigsForUserJob` is dispatched.

Rules:

- Gift activation creates configs.
- Referral logic depends on the invited user activating a code, not on who paid for it.
- Keep trial, paid, and gift post-activation behavior aligned.

## 7. Renewal

Flow:

1. Scheduler runs `RenewSubscriptionsCommand`.
2. `SubscriptionService::renewEligibleSubscriptions()` iterates users.
3. `renewOrCreateSubscription()` checks active `PaymentPeriod`, renewal window, and balance.
4. If eligible, the app creates the next subscription period.
5. The app creates an approved negative `subscription` transaction.

Rules:

- Renewal does not directly enable/disable configs.
- Config access is reconciled by a separate command/job.
- Expiry reminders are sent by `subscriptions:send-expiry-reminders`.
- Reminder anti-spam is stored in `subscription_expiry_notifications` and tied to a specific `user_subscriptions` row.
- Reminder windows: 3 calendar days, 2 calendar days, 1 calendar day, and 6 hours before the end of `end_date`.

## 8. Giveaway Prize

Flow:

1. `GiveawayDrawService` stores winner and prize slot.
2. `GiveawayGrantService` calls `SubscriptionService::grantGiveawayMonths()`.
3. The app creates a free `user_subscriptions` row with `source=giveaway`.
4. No negative billing transaction is created.
5. `users.subscription_expires_at` is synced by `syncUserSubscriptionExpiry()`.

Rules:

- Prize grants do not use standard payment flow.
- Prize grants must not change renewal or billing semantics.
- If the user already has an active or future subscription, the prize is appended after the latest period.

## 9. Config Provisioning And Reconciliation

`configs:disable-overdue-debtors`:

- disables WireGuard and VLESS configs for users without access
- re-enables configs when users regain access
- runs every 5 minutes
- also runs through queued `ReconcileUserAccessStateJob` after paid/trial/gift activation

`DispatchDefaultConfigsForUserJob` creates missing default configs.

Correct reactivation usually needs both steps: create missing configs, then reconcile enabled/disabled state.

## 10. `/connect` And Whitelist Output

### Unified configuration editor

The Network menu has separate pages for Servers (synchronized inbounds), Proxies, External subscriptions, Configurations (saved publication profiles only), and Subscriptions (distribution). Sources are created and maintained on their respective pages; newly created proxy and external sources default to no direct legacy publication, while existing visibility settings stay unchanged. Server/inbound synchronization behavior remains unchanged for existing legacy consumers. The profile editor begins with basic data and the client display group, followed by existing sources, JSON/URI format, JSON-only routing/DNS/geodata and outbound groups, then review. URI and preserved-source JSON hide the inapplicable routing and groups steps. Navigation is unrestricted and visual preview shows actual output protocol, security and transport when known. An inbound references the local synchronized ID and never creates or modifies an inbound in 3x-ui. Editing inbound source flags and old per-server ordering is independent of saving server credentials. Existing source records and subscription items are not replaced automatically. The catalog filters active/inactive profiles and format. An unused profile may be deleted only after it is removed from all subscription compositions, has no user assignments/price history, and is deactivated if still published through a legacy endpoint. Deletion does not delete shared resources or raw source records.

New profiles reuse the Xray custom config storage and its existing ordered shared rules, user assignments, and group builder. The editor infers the internal type from the explicit source selection: single inbound, proxy or whole external feed, or mixed custom profile. Non-legacy profiles may change composition in place without replacing their ID or subscription references. Existing legacy custom profiles retain their internal type and existing individual external node selections are never expanded into an entire feed on edit. Selecting an inbound, whether in a standalone profile, mixed custom profile or outbound group, does not implicitly include its associated proxy. Proxy nodes retain the inbound ID for routing but must be selected by their own proxy ID. The same explicit source matching is used for preview and JSON/URI subscription delivery. Whole external subscriptions resolve their current nodes dynamically after synchronization. A protocol allowlist (empty means all) filters the current nodes and actual output protocols; a foreign multi-outbound JSON profile must match every allowed protocol, rather than silently dropping outbounds. Typed external profiles support per-node delivery (same rules for each eligible current node), or combined JSON delivery using explicit groups or an automatic external-pool. Combined output cannot silently flatten a complex imported JSON profile; unsupported combinations are excluded with a preview warning. URI and preserved-source JSON cannot be combined. Existing grouped typed profiles keep their combined mode on migration. JSON can apply profile-specific routing and balancing; an external source can instead retain the original imported JSON settings. URI publishes compatible URI nodes as base64 and cannot carry arbitrary routing, DNS, geodata or balancing; display groups are available in the admin preview but not encoded into URI. Only token-required subscriptions may select URI profiles. Static Free JSON retains the existing dedicated Free-source restrictions, and other static formats retain existing external-source behavior.

### Subscription type builder

The authenticated `/subscription-types` admin CRUD has separate index, create, and edit pages. Each preset stores a slug, output kind, format, active state, placeholder setting, and ordered source list in `subscription_types` and `subscription_type_items`. For new items the source picker offers saved Xray publication profiles and, temporarily, direct external subscriptions. External sources are included only when explicitly selected and enabled, subject to the existing access and readiness rules. Existing server and proxy items remain visible as legacy entries with their settings and order intact; they may be removed explicitly. The existing write and preview contracts still accept legacy entries for compatibility. Each source row can be disabled for this preset without removing it, changing its order, or changing the source globally. Existing rows stay enabled by default. Incompatible sources can be saved disabled; enabled configuration profiles must match the subscription output format (JSON or URI). Existing legacy profiles remain JSON; the migration keeps their original automatic legacy publication and assignments. New profiles are selected explicitly in the subscription builder and do not enter legacy output by themselves. With Free JSON and no token, a custom profile must be selected and enabled, marked Free in the type, globally active/public/free. Without a selected service account, it can target only active, ready, globally free external subscriptions or their individual nodes. To include local public inbounds or ready proxy nodes, create a **Free service source** account in Users, assign only dedicated shared VPN clients to it, and select it as the **Free nodes account** on the Free JSON type. The account must have no personal access credentials or tokens. Each configured local target must have an active enabled client on that account; monitoring probes never qualify. The billing reconciler does not switch off the dedicated VPN clients of a currently eligible account merely for having no paid subscription. Other static types only output free external subscriptions. Saving enabled JSON profiles adds the existing health-check user to their assignments without replacing any owners, changing visibility, or using that user’s credentials in subscriber responses.

The page can preview its current unsaved lineup for a representative active non-admin user, an admin, a user without an active subscription or with debt, or one selected from user search. It shows the user's subscription, access, and debt status with the generated configuration; configuration output is built by the same service used by the public subscription link. Section 3 shows all three preview options and refreshes automatically as the source selection, order, enabled and Free flags, or preview audience change. Incy / Happ shows the ordered profile names by default. Oksana Client adds the category and subtitle when present. JSON shows the raw JSON payload. It generates Xray JSON for types that publish URI links or YAML. The exact public response is also available.

The public URL is `/subscription/{slug}`. Each type has a `requires_user_token` toggle. V1 and V2 default to requiring `?token={user_uuid}`; Free defaults to a static link with no token. Static types accept external subscriptions that are free at the source or marked Free in the type. Static Free JSON can also serve explicitly enabled public Free Xray profiles with the restrictions above. For a dedicated account, the saved Free type and enabled item are the source assignment. Editing the Xray profile preserves assignments needed by active Free types, and an absent manual assignment does not interrupt an explicitly configured dedicated Free type. Default external-only mode still requires the health-check association. The server never exports health-check credentials. The selected shared VPN keys are intentionally consumable by anyone who obtains the static URL; placing it in the app does not make the URL private. Rotate or disable those keys at the VPN server to revoke already downloaded profiles. A missing health-check assignment, disabled/private/paid profile, or disallowed dependency is excluded at runtime. Only active, ready sources are emitted. Static responses do not include user traffic/device headers or create user connection records. Token-required types can include paid external subscriptions and paid configuration profiles in the matching format for users with an active subscription and non-negative balance, regardless of type kind. A Free checkbox on each selected source is saved with the subscription type item. For external subscriptions and custom JSON configs, it waives the paid-access requirement for that type. Active and ready checks, private profile assignments, and the availability of enabled user configs still apply. The migration creates V1 (`v1`), V2 (`v2`), and Free (`free`) presets and copies their initial source selections from the existing V1/V2 visibility and external-subscription inclusion settings. Free initially selects active external subscriptions marked free. JSON Free output uses the separate `connect_free` routing scope; external profiles continue using the `external` scope.

These presets use a separate builder. Existing `/connect`, `/connect-v2`, whitelist, mini-app link generation, and their output behavior are unchanged. The public reverse proxy must forward `/subscription/*` to this Laravel route before the new links can be used through a separate subscription host.

Main `/connect`:

- Built by [UserSubscriptionService](/Users/alexandersustavov/projects/home/wireguard-vpn-app/app/Services/Subscriptions/UserSubscriptionService.php).
- `Subscription-Userinfo` upload/download totals sum daily traffic deltas for the active subscription's current monthly cycle, anchored to its `start_date` and ending at the next monthly anniversary (exclusive). Deltas from all servers are aggregated per user and date; a panel counter decrease is treated as a counter reset. Daily totals are retained for 90 days. When there is no active subscription, reported usage is zero.
- Successful requests update `user_connected_devices` by user, `User-Agent`, and route `connect`.
- `skip_connection=true` disables device tracking for admin requests.
- Output includes regular user VLESS nodes and external subscriptions with `include_in_main_subscription`.
- External subscription `filter_pattern` includes names matching its case-insensitive Unicode regular expression, then `except_pattern` excludes matching names. Both fields are optional; invalid expressions are rejected during preview and save.
- Ordering is explicit: `servers.sort_order`, `vless_external_subscriptions.sort_order`, `xray_custom_configs.sort_order`, `xray_inbounds.sort_order`, and `proxies.sort_order`.
- Active Xray custom JSON profiles use the same shared connect-group order and are not appended unconditionally at the end of JSON output. Public profiles are emitted for every user; private profiles (`is_public=false`) are emitted only for assigned users. The technical health-check user can inspect all active custom profiles.
- `proxies.server_id` makes proxy variants part of one server. `hide_main_node_name` makes the proxy display name stand alone. Each proxy has independent `is_visible_in_connect` and `is_visible_in_connect_v2` flags, both enabled by default. Inbound version visibility gates direct nodes only; a proxy variant follows its own flag and can remain visible when the parent inbound is hidden, provided the inbound, server, and client config meet the normal active/public eligibility requirements.
- Soft-deleted servers are excluded.
- INCY requests receive Telegram links through `Support-Url`, `Profile-Web-Page-Url`, and `Announce-Url`: bot, news channel, and community chat.
- INCY responses also send `Hide-Url: true` and `Hide-Proxy: true` to hide subscription and proxy editing controls when supported by the client.

`/connect-v2`:

- Resolves the user from the plain `users.uuid` query token.
- Returns the same plain JSON subscription for every client through the universal URL. It does not inspect `User-Agent`/`app` or apply client-specific filtering. Standard metadata and support headers remain enabled; only config-hiding headers (`Hide-Url`, `Hide-Proxy`, `Hide-Settings`) are suppressed.
- Request tracking stores the matched user, user agent, and query parameters so subscription-link scans can be audited.
- The mini-app's client links use unencrypted client import schemes around the configured public `/start?token=...&app=...` URL. The `/connect-v2` endpoint returns JSON; generated mini-app deep links do not use encrypted payloads.
- Mini-app deep-link fields use the public `connect` `/deep-link/{client}?token=...` URL, which the reverse proxy forwards to `/connect-v2/deep-link/{client}` and redirects into the selected client. INCY and Happ use their encrypted import formats. V2RayTun temporarily uses the plain `v2raytun://import/{start_url}` form while its official API integration is pending.
- Mini-app keeps the copyable `connect_v2_link` (`/start?token=...`) in the API for compatibility, but currently hides its "new subscription" block. The visible manual subscription block is `connect_v1_link` (`/subscription?...`) with copy and QR actions.

Public `connect` reverse-proxy contract:

```caddyfile
connect.oksana1984.ru {
    handle /start {
        rewrite * /connect-v2?{query}
        reverse_proxy https://panel.oksana1984.ru
    }

    handle /deep-link/* {
        rewrite * /connect-v2{uri}
        reverse_proxy https://panel.oksana1984.ru
    }

    handle /subscription {
        rewrite * /connect?{query}
        reverse_proxy https://panel.oksana1984.ru
    }
}
```

The mini-app must use `connect.oksana1984.ru` for `/start`, `/deep-link/*`, and legacy `/subscription` links. `panel.oksana1984.ru` is the upstream only and must not be exposed in user-facing subscription links.
- External config names prefer `Название в connect-wl` when it is configured.
- Legacy `/connect-v2/deep-link/{client}` routes remain available for compatibility with existing non-mini-app callers.
- External subscriptions are included only when `include_in_connect_v2` (`Отображать в connect-v2`) is enabled. The flag also controls external profiles included in connect-v2 custom JSON profiles.
- Each profile object in the existing JSON array includes `subtitle` and `group: {id, name, is_default, sort}` when assigned, or `group: null` otherwise. Local VLESS profiles inherit both values from their config, external profiles inherit them from the external subscription, and custom Xray profiles inherit them from their custom config. Only one group may be default. This metadata does not affect profile generation or access eligibility.
- Local Xray-backed configs, including AmneziaWG, are included only when the config and server are active and the inbound is active, public, and visible for the requested connect format.

WireGuard/AmneziaWG output:

- URI output normalizes links before serialization.
- The app reads both legacy-encoded and raw `wireguard://...`.
- URI subscription output keeps WireGuard links raw so keys containing `/` survive client import.
- 3x-ui `amneziawg` inbounds are stored as Xray-backed configs with `protocol=amneziawg`.
- `/connect` emits AmneziaWG as `amneziawg://{base64url-conf}` where payload is native `.conf`.
- Mini-app download/QR flows decode that URI back to native `.conf`.

JSON output:

- `/connect-json` returns full Xray-style JSON configs, one object per node.
- Objects include per-node `remarks` and `outbounds`; shared `dns`, `routing`, and `inbounds` come from app config.
- Routing rules live in `xray_routings` with `outbound=direct|proxy|blocked`, JSON `rules`, JSON `subscription_types`, order, active state, and target arrays. Supported scopes are `connect`, `connect_v2`, `connect_free`, `connect_wl`, and `external`.
- `/xray-routings` imports RoscomVPN/INCY JSON into `xray_json_settings` and generated Direct/Proxy/Block rules into `xray_routings`.
- Empty `xray_inbound_ids` and `external_subscription_config_ids` mean a rule applies nowhere.
- JSON builder selects local rules by output scope and external-node rules through the separate `external` scope, even when those nodes are included in another subscription output.
- Imported geodata URLs are validated and cached in `storage/app/xray-geodata`; unchanged `LastUpdated` reuses cache, changed `LastUpdated` downloads again.
- Geodata replacement is atomic; failed downloads keep old active rules.
- Laravel does not run Xray Core locally. JSON output includes Xray `geodata.assets` so the client downloads `geoip.dat` and `geosite.dat`.
- INCY recipients can receive a generated routing profile header; each subscription type may select an active public GeoIP/GeoSite resource or use automatic common-pair detection. Different managed custom sets are expanded independently. See [Geodata builder](geodata-builder.md#incy-compatibility-and-subscription-wide-geodata).
- `UseChunkFiles` is kept as import metadata only.
- If no global or target-matching routing rules exist for a generated profile's scope and target, the builder falls back to `config/connect_json.php`; rules selected for a different inbound or external config do not suppress that fallback. Stored upstream JSON profiles keep their original routing until a matching app-managed rule overrides it.
- `/connect-v2` uses its own `connect_v2` routing scope. External nodes embedded in any generated subscription use `external`; their upstream JSON routing remains intact when no matching app-managed external rule overrides it.
- External JSON profiles preserve upstream routing, balancers, and profile-level settings. In external profile routing rules, `geosite:direct` domain matchers and `geoip:direct` IP matchers are normalized to their corresponding `private` categories, including when app-managed rules replace upstream routing. Matching app-managed rules can override upstream routing.
- Each external subscription selects its geodata policy. “Из конфига с резервом” prefers each profile's own assets, then fills missing files from the selected reusable resource and global assets. “Из админки” uses the selected resource and global fallback, ignoring the profile's upstream geodata. Existing subscriptions with a selected resource migrate to the admin choice. The edit page shows the original `geodata` object for each imported or previewed config. Sync stores the object and its URLs, without downloading the `.dat` files.
- Health probes use the same geodata policy, cache HTTPS geodata assets from external profiles and selected resources, then point Xray at app-managed files only when every referenced geoip/geosite file matches its recorded hash. If assets are partial, Xray uses its normal asset lookup.
- Empty `tcpSettings: []` and HTTP inbound `settings: []` are normalized to objects for Xray compatibility.

Custom Xray JSON configurations:

- `xray_custom_configs` stores reusable JSON profile definitions and builds the final profile per user request.
- `xray_custom_configs.is_public` determines access. Public profiles are shared globally; private profiles are available only to users selected in the custom config editor or assigned from a user's edit page. Removing an assignment also removes its price history. One-time prices are maintained in the admin user edit page and do not alter subscription renewal billing.
- A custom profile can select local Xray inbounds, external subscriptions, and proxies. The Site Routes section attaches ordered shared records by ID from the `/xray-routings` catalog through `xray_custom_config_routing`. Admins can open and update the same record from either screen. The custom config editor displays route IDs and supports searching by ID or name. Replacing an attached route keeps its priority in the config.
- Explicitly selected local inbounds and proxies in custom profiles ignore the standard `/connect` and `/connect-v2` visibility flags; they must still meet the normal active/public eligibility rules, and subscriber proxies must be ready.
- External subscriptions are stored by subscription ID. Every current config belonging to a selected subscription is loaded when the profile is built, so sync changes are reflected automatically without editing the custom profile.
- Selected local nodes still require the requesting user's active, enabled configs and active, public servers/inbounds; explicit custom selection bypasses only the standard V1/V2 visibility flags. External nodes remain subject to the user's external-subscription access rules, and custom profiles do not grant access to another user's configs.
- Custom profiles may select reusable global DNS settings and geodata assets and may provide additional base Xray settings such as policy, inbounds, and balancers.
- Custom profiles may select different geodata resources for `incy`, `happ`, `v2raytun`, and `other`. The explicit `app` parameter selects the profile; unknown or missing clients use `other`, and the legacy `geodata_id` remains the fallback.
- WireGuard and XHTTP nodes are retained in generated client subscriptions. They are not removed automatically without a verified incompatibility for that specific client.
- Custom profiles may define ordered outbound groups. Each group can select its own local inbounds, external subscriptions, or proxies and is emitted as an Xray balancer with `roundRobin`, `leastPing`, `leastLoad`, or `random` strategy.
- A group can fall back to another group; the fallback group may itself contain several nodes, so ordered fallback chains and multi-node fallback pools are supported through balancers and loopback outbounds.
- The site-route modal opens a visual editor for conditions and destinations. JSON mode edits the same ordered `rules` array. Domain, IP, and protocol values within each condition are sorted alphabetically. Rules follow the priority set in the editor. Use `outboundTag` for `direct`, `block`, or `proxy`, and `balancerTag` for a named group. In grouped profiles, `proxy` on a newly attached route selects the first active group. Grouped profiles append the direct catch-all when they have no site rule matching all TCP and UDP traffic. A shared record can be attached to many configs and is read on each generation.
- The migration moves embedded site routes into shared records and links previously selected templates in their original order. Migrated site routes retain their grouped-profile behavior. Previously selected templates retain subscription and source filters. Newly attached records are explicit routes in the selected config.
- `leastPing` and `leastLoad` receive generated observatory settings when the custom profile does not provide compatible settings.
- Admin preview supports all available nodes or a selected user and uses the same user-specific builder.
- Custom profiles are available through `connect-custom/{slug}` with the same encrypted `tg`/`i` credentials as `/connect-json`.

Global Xray resources:

- `xray_routing_geodata` stores reusable external `geoip.dat`/`geosite.dat` URLs and cached assets.
- `xray_routing_dns_settings` stores reusable DNS server lists, query strategy, and parallel-query preference.
- One active DNS resource can be marked as the default for all simple JSON configs; custom configs may override it with their selected resource.
- Xray routing rules support a global scope for all simple JSON configs in addition to local inbound/server-specific targets.
- Routing rules can target proxies through `xray_routings.proxy_ids` in addition to local inbounds and external subscription configs.

Whitelist `/connect-wl-version-2`:

- Uses `VlessExternalSubscriptionAccessService`.
- Tracks connected devices with route `connect-wl`, unless `skip_connection=true`.
- Includes external subscriptions with `include_in_whitelist`.
- Defaults to `format=json`; URI/base64 output is explicit through `format=uri`, `format=links`, or `format=raw`.
- External source can be `direct` or `incy`.
- For `incy`, backend follows an HTTP redirect to `incy://...` or decodes a direct `incy://...`, then continues normal sync through the decrypted subscription/direct URL.

Expired subscriptions:

- `/connect` and whitelist output include the placeholder `Your subscription has expired`.
- Free external subscriptions with `is_free` can still be returned.

## 11. External VLESS Subscriptions

Entities:

- `vless_external_subscriptions`
- `vless_external_subscription_configs`

Key flags:

- `include_in_main_subscription`: include configs in `/connect`
- `include_in_whitelist`: include configs in whitelist output
- `include_in_connect_v2`: include configs in `/connect-v2`
- `is_free`: allow configs without active subscription
- `is_active`: source is active
- `is_ready`: source finished sync and can be used
- `sort_order`: external group position among local servers in `/connect`

Sync rules:

- Scheduled and manual sync dispatch `SyncVlessExternalSubscriptionJob` through `Bus::dispatch(new SyncVlessExternalSubscriptionJob(...))`.
- External HTTP subscription fetches and INCY redirect resolution share the INCY client headers. Preview and sync append the configured device `hwid` query parameter when absent, preserving an existing `hwid` and other query parameters. The HTTP client negotiates transport and compression; an existing `If-None-Match` header is retained.
- A source may select an existing SSH server for HTTP retrieval; blank keeps direct loading. Preview, scheduled/manual sync, and INCY redirect resolution share the selection. The server runs a fixed HTTPS-only curl request, resolves and pins public addresses remotely, bounds redirects, response size, and time, and does not fall back to direct fetching on error.
- The preview reports the upstream HTTP status, decoded format, candidate count, parsed entries before name filters, and per-entry skip reasons without exposing raw rejected URIs or JSON. HTTP 304 keeps existing synchronized configs and is not an empty response.
- JSON sources store the original profile in `vless_external_subscription_configs.json` next to the normalized URI link.

Naming:

- One config: use `connect_name_prefix` as-is.
- Multiple configs: use `Prefix 1`, `Prefix 2`, and so on.

## 12. Mini-App Screens Related To Subscription

Detailed UI flows:

- [docs/telegram-mini-app-user-flows.md](/Users/alexandersustavov/projects/home/wireguard-vpn-app/docs/telegram-mini-app-user-flows.md)
- [docs/telegram-mini-app-state-machine.md](/Users/alexandersustavov/projects/home/wireguard-vpn-app/docs/telegram-mini-app-state-machine.md)

Important screens:

- `Payments`
- `WireGuard`
- `VLESS`
- `VLESS White List`
- `Home`
- `Giveaway`

## 13. Required Checks For Changes

For subscription changes, usually check:

1. Trial flow.
2. Paid immediate activation flow.
3. Paid approval flow.
4. Gift activation flow.
5. Renewal flow.
6. `DispatchDefaultConfigsForUserJob`.
7. `configs:disable-overdue-debtors`.
8. `/connect` and `/connect-wl-version-2`.

## 14. Expected Tests

Minimum:

- Feature test for activation API scenarios.
- Feature test for command/job paths when post-activation behavior changes.
- `/connect` output test when subscription output changes.

Useful examples:

- [tests/Feature/TelegramAppConnectionRoutesTest.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/tests/Feature/TelegramAppConnectionRoutesTest.php)
- [tests/Feature/CreateDefaultConfigsForActiveSubscribersCommandTest.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/tests/Feature/CreateDefaultConfigsForActiveSubscribersCommandTest.php)
- [tests/Feature/RenewSubscriptionsCommandTest.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/tests/Feature/RenewSubscriptionsCommandTest.php)
- [tests/Feature/TelegramAppSubscriptionCodeTest.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/tests/Feature/TelegramAppSubscriptionCodeTest.php)
- [tests/Feature/VlessConnectTest.php](/Users/alexandersustavov/projects/home/wireguard-vpn-app/tests/Feature/VlessConnectTest.php)

### Assembled subscription health checks

- Scheduled and manual runs enumerate active saved subscription types. Token-required types are built with the isolated health-check account; static types use actual public-static delivery. Standalone external feeds, custom configurations and direct inbounds are no longer probed or summarized. Missing technical credentials are provisioned only for selected local dependencies.
- In **Subscriptions → Проверка подписок**, configure up to six HTTPS tests per subscription. Each emitted JSON/URI profile inherits them unless its own test list is saved. Overrides are scoped to subscription, display group and profile name (duplicate names are distinguished by occurrence); a renamed profile inherits defaults. Existing subscriptions retain the former five default destinations until configured.
- Expectations: open = HTTP 2xx/3xx; blocked = explicit blackhole route or failed HTTP connection / 403 / 451 with an additional successful control test; direct = HTTP 2xx/3xx plus an observed Xray access-log route through an unchained freedom outbound from the monitor host. Direct requests go through the actual profile, never around it. Redirects are not followed. Private/local targets are rejected and DNS must resolve to globally routable addresses. HTTPS probes do not prove mobile-app, UDP, or call functionality.
- Each profile uses an isolated Xray SOCKS listener, encrypted queued payload, and temporary route logs. Older runs cannot overwrite newer runs or settings edits. The previous completed result is preserved only while the identical profile/test suite is being rechecked. Unsupported formats or cores are reported separately.
- Telegram sends a compact PNG summary with healthy/total emitted profiles for each active type and unhealthy or partially healthy groups (text fallback only if image rendering fails). Expected Xray config/profile rejection is stored as a failed test result rather than reported as an application exception; the profile detail explains the affected routing/geodata rule without exposing raw config. Pending, stale and unsupported profiles are never counted as healthy. Historical standalone records are retained but no longer displayed or summarized.

### Subscription response headers and client version

- Each saved subscription can configure response metadata in its own edit form. Defaults include the same support, profile page and announcement links as legacy /connect-v2. An explicitly empty list removes optional links; profile title, update interval (24 hours unless overridden), body format, cache controls, user traffic/expiry and device limits retain their normal server-generated defaults. Profile titles can use UTF-8 (encoded as base64 when configured); links use HTTP(S), and interval is hours (1–168). Extra metadata is limited to application namespaces; transport, authorization, cookies, traffic and quota headers cannot be overridden. Never put secrets in response headers because static subscriptions are public.
- New token-required subscription fetches are recorded with route `sub.<slug>` (not the generic route name). Anonymous static/Free requests remain anonymous; no user association is inferred. Existing route history stays intact.
- Oksana VPN Client sends `OksanaVPN-Client/<version>` on subscription requests. Device records retain the original User-Agent and the latest reported `client_version` and show `OksanaVPN-Client <version>`. On the same user and route the legacy Desktop identifier and new versioned client share a stable hash, so upgrades do not create duplicate history rows. This is a client-reported version, not device attestation; separate physical devices with the same client identity may share a record, as before.
