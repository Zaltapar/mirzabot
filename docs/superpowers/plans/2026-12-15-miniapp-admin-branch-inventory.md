# Admin branch inventory — miniapp admin (Plan 1 Task 0 gate artifact)

Date: 2026-12-15 · Branch: `miniapp-admin-delete` · Sources (read-only): `admin.php` (11590 lines), `api/*.php`, `panel/*.php`, `panel/agent/*.php`, `index.php` · Authority: spec `docs/superpowers/specs/2026-12-15-miniapp-admin-and-subscription-delete-design.md` §B.4/§8/appendix, Plan 1 frozen contract table (lines 72–109).

## Gate statement

Every `admin.php` `elseif` branch (786), every Token-API action in the 13 enumerated `api/*.php` files, every `panel/*.php` + `panel/agent/*` page/POST action, and the `index.php` rows below has exactly one row with a miniapp endpoint (frozen Phase 1 name, or a named Phase 2/3 action from spec §B.4) **or** an explicit `OUT:<reason>`, plus a phase (1/2/3). **Unclassified branches: 0.** Bot wizard continuation steps (`$user['step']` branches and inner `elseif` guards inside a wizard) are classified to the endpoint of their wizard — they are not separate miniapp actions, and the row notes say so where it matters. Wildcard callback families (`preg_match`) appear once per concrete `elseif` line; where one line carries a family (e.g. `next_pageuser_<id>`), the trigger column shows the pattern and the semantics column shows the payload (id) — no line is hidden.

## Counting method and grouping arithmetic

- `grep -c elseif admin.php` = **786**; `grep -n elseif admin.php | wc -l` = 786; `grep -o elseif admin.php | wc -l` = 786 (one occurrence per line; no line carries two `elseif`). Inventory §A row count = **786**, one row per `elseif` line, numbered by source line. No grouping arithmetic is needed: 786 lines → 786 rows.

- Caveat recorded for downstream: the 786 count includes *nested* inner `elseif` guards (e.g. admin.php:5342 `result.code==='already'`, :6025 `online_at==='offline'`, :6490/:6498 pro-rata branches, :8929+ inbound key loops). Those rows are classified to their enclosing flow's endpoint. Conversely, plain `if` entry branches that open a chain (e.g. the initial `if` before :571, and the inline-query `if` at admin.php:9592) are not `elseif` and therefore not in the 786; the inline-query admin search is recorded in Checklist §I.16 as Phase 1 `admin_services_list` (`q`) so it is not lost.

- Phase counts (admin.php §A only): Phase 1 = **104**, Phase 2 = **605**, Phase 3 = **77** (sum 786). §B/§C/§D rows are counted separately below and are not in this sum. OUT navigation rows carry the phase of their destination domain (admin entry = 1, settings/support menus = 2).

- Semantics column is extracted from the block following each `elseif` up to the next `elseif`: `update(table.column)`, raw INSERT/UPDATE/DELETE, `select(table)`, `ManagePanel->…`, and named helpers (`admin_manual_*`, `DirectPayment`, `receipt_*`, `addBalance`, …). It is a faithful index, not a paraphrase of user-visible text; **the Checklist (§I) is the normative semantics record** for Tasks 8/10/11/12/13/14 — where §A shorthand and §I differ, §I wins.

- `[CREDENTIAL §B.3 write-only]` marks a block that reads/writes a secret field (panel url/password/secret_code, gateway api key/merchant/webhook secret, `botsaz.bot_token`/`webhook_secret`, wallet/card identifiers, `admin.password`, OIDC secret). Per spec §B.3 these are never returned by miniapp reads (`configured`+last-4 `hint` only), empty write = keep, `clear_<field>` wins, mask-prefixed value → 422. The main bot key (`config.php`) has **no row**: it is never exposed or editable (§B.3).
- **Credential phasing policy (spec §B.4 splits, aligned in §I.17):** any row that writes/creates gateway/panel/bot-token secret values (a `PaySetting` gateway api/merchant/token/webhook value, `marzban_panel.url_panel`/`password_panel`/`secret_code`, or a `botsaz.bot_token`/`webhook_secret` collection/insert/update) is **Phase 3**. An entry/list/read wizard row for that domain may keep the earlier domain phase **only** when its row explicitly says read/entry/no credential write in this row (the secret write is the following named step). Wizard entry steps that merely name/collect non-secret context are not credential writes.

## Frozen Phase 1 contract coverage (28 actions)

| Action | Method | Source rows in this inventory | Phase |
|---|---|---|---|
| `delete_service` | POST Part A (new, Task 3) | no admin.php branch — new Part A action; predecessor api/miniapp.php mini_delete_expired; bot analogue index.php removeauto- (OUT below) | 1 |
| `admin_stats_overview` | GET | admin.php:760,844,848,854,860,868,876,879,887 | 1 |
| `admin_users_list` | GET | admin.php:2993,3755–4462 lists,9784–9940,11083–11249 (Balance<0) | 1 |
| `admin_user_detail` | GET | admin.php:2996–3164 show_info/manageuser_ | 1 |
| `admin_user_payments` | GET | admin.php:4635 viewpaymentuser_ | 1 |
| `admin_user_balance_log` | GET | admin.php:4658 balancelog_ | 1 |
| `admin_user_balance_adjust` | POST | admin.php:4463,4480,4505,4522,5206(deduct/add),9068(zero variant) | 1 |
| `admin_balance_manual_credit` | POST | admin.php:5101,5171,5206(payment) | 1 |
| `admin_user_block` | POST | admin.php:4547,4562,4567,4602 | 1 |
| `admin_user_verify` | POST | admin.php:4591,4596 (+9059 channel variant → Phase 2) | 1 |
| `admin_user_confirm_phone` | POST | admin.php:4631 | 1 |
| `admin_user_affiliates_remove` | POST | admin.php:4739 (bulk only; single-detach :4731 → Phase 2 `OUT:deferred`, no frozen payload, §I.5) | 1 |
| `admin_user_location_limit` | POST | admin.php:10691,10696 | 1 |
| `admin_user_hide_panel` | POST | admin.php:9111 (+9108 entry) — panel_name required extension, see Checklist §I.4 | 1 |
| `admin_user_send_message` | POST | admin.php:1814,1819,1831 | 1 |
| `admin_services_list` | GET | admin.php:5909,9627–9783 | 1 |
| `admin_service_detail` | GET | admin.php:5912,5919,6025 manageinvoice_ block | 1 |
| `admin_service_extend` | POST | admin.php:9448,9475,9487,9521 | 1 |
| `admin_service_disable` | POST | admin.php:10905,10942 (single-invoice only; queued `activeconfig-`/`disableconfig-` :9089/:9098 → Phase 2 `OUT:deferred`, no frozen payload, §I.8) | 1 |
| `admin_service_remove` | POST | admin.php:4744 removeservice- | 1 |
| `admin_service_remove_refund` | POST | admin.php:4753 removeserviceandback- | 1 |
| `admin_service_hard_delete` | POST | admin.php:10966,10979 removefull-/confirmremovefulls- | 1 |
| `admin_remove_requests` | GET | no admin.php list branch; source cancel_service status='waiting' (created index.php:3275–3278); entry buttons index.php:3332–3333 | 1 |
| `admin_remove_request_decide` | POST | admin.php:6435,6451,6458,6490,6498,6542,6563 | 1 |
| `admin_receipts_list` | GET | admin.php:9303,9338 + 4635 review keyboards | 1 |
| `admin_receipt_confirm` | POST | admin.php:2420 Confirm_pay_ | 1 |
| `admin_receipt_reject` | POST | admin.php:2586,2623,9332(bulk) | 1 |
| `admin_receipt_override` | POST | admin.php:2202,2244,2252,5464,5517,5571 (+5206 payment path) | 1 |

Coverage check: all 27 `admin_*` frozen actions + `delete_service` appear above. Two have **no direct `admin.php` list/read branch** and are sourced as stated (not hidden): `delete_service` (new Part A action) and `admin_remove_requests` (list source is `cancel_service` rows created in `index.php:3275`). Proposed non-frozen endpoints introduced by bot surfaces (Task 14/Phase 2 must add them to the frozen table or explicitly defer): `admin_receipt_refund_held` (admin.php:5367), `admin_receipt_delete` (admin.php:9585). Any other Phase 2/3 glob (`admin_panels_*` etc.) is the spec §B.4 group name, to be refined 1:1 by the Phase 2/3 plans from these rows.

**Planned frozen-contract amendments (controller-ruled in preflight R3/R5/R8 — apply to Plan 1's frozen table before the named tasks dispatch; not silent drift):** (1) `admin_user_hide_panel` POST additionally requires `panel_name` (M11 parser key) because `marzban_panel.hide_user` is panel-scoped (§I.4) — Task 10. (2) `admin_receipts_list` gains optional `receipt_id` filter (R8) — Tasks 8/14. (3) `admin_remove_request_decide` response gains `refunded` (credited amount) and payload gains optional `amount` for the manual-amount approve variant (R3) — Task 13. (4) `admin_receipt_refund_held` (admin.php:5367) is a Phase 1 receipt-review endpoint to be added to the frozen table before Task 14 (R8 full-clone ruling); until amended, Task 14 must not ship it under a different name. (5) Queued `activeconfig-/disableconfig-` per-user scope (§I.8 flow 2) is Phase 2 `OUT:deferred` (no frozen payload) — frozen `admin_service_disable` is single-invoice only; single-detach affiliates (admin.php:4731, §I.5) is likewise Phase 2 `OUT:deferred` (no frozen payload), frozen `admin_user_affiliates_remove` is the bulk operation only. (6) **DECISION REQUIRED before Task 11 dispatch — extend panel-failure rollback vs R4 full clone:** bot behaviour (§I.7, admin.php:9487-9521) intermediately overwrites invoice `name_product`/`price_product=0`/`Volume`/`Service_time` *before* the panel `extend` call and, on panel failure, leaves those intermediate writes in place with no rollback; the Plan 1 Task 11 frozen expectation (plan Task 11: panel failure → 502 with no local change claimed) instead implies no local change on failure. Controller must settle clone-with-intermediates vs rollback/no-local-change before Task 11 is dispatched; this inventory records both poles and does not decide. (7) **DECISION REQUIRED before Task 14 dispatch — receipt override variants vs frozen `amount>0` manual-credit payload:** bot behaviour (§I.11) has three distinct override variants — deliver (`dup_override_`, `DirectPayment`, no entered amount), wallet-credit (`dup_override_credit_`, entered amount → `admin_manual_payment_credit(...,allowDup=true)`), and deposit (`override_deposit_`, `credit_topup`); the Plan 1 frozen payload (plan:101) is `admin_receipt_override {receipt_id, amount>0, reason}` → manual-credit-with-override flow, which maps cleanly only onto the wallet-credit variant. Controller must settle how the deliver and deposit variants map (separate payloads/actions, or excluded/deferred) before Task 14 is dispatched; this inventory records both poles and does not decide.

## §I — R1 normative semantics checklist (Tasks 8/10/11/12/13/14 consume this section verbatim)

Controller rulings applied: **R1(a)** (this checklist is mandatory), **R3** (bot pro-rata/manual semantics for remove-requests), **R4** (full bot extend clone), **R5** (soft-remove keeps M4 gate; remove+refund keeps bottype scoping as documented deviation; hard-delete frozen shape), **R6** (Task 10 writes derived from bot branches below), **R8** (receipt list gains optional `receipt_id`; full bot receipt clone; no invented lock-409; idempotency store only on success/terminal envelope).

### I.1 Balance log + balance helpers (Task 8/9)

- **Store:** table `BalanceLog`, written only by `log_balance_change(string $userId, int $amount, int $before, int $after, string $source, string $reason='', string $actorId='0', string $refId='')` at `function.php:2814-2834`. INSERT columns exactly: `(id_user, actor_id, amount, balance_before, balance_after, source, reason, ref_id, created_at)`; `created_at` = `Y-m-d H:i:s` Asia/Tehran now; `reason` truncated to 255 chars (`mb_substr`), empty reason/ref stored as SQL `NULL`. Frozen `admin_user_balance_log` item `{time,amount,before,after,source,reason,actor_id,ref_id}` maps 1:1 (`time←created_at`); bot display reads last 10 `ORDER BY id DESC` (admin.php:4666) and labels sources `deposit|manual|manual_override` (unknown source passes through raw, :4672-4687). No other balance-log table exists.
- **`addBalance($userId,$amount)`** (`function.php:2136-2145`): **positive-only** — `$amount<=0` is a silent no-op (return). SQL `UPDATE user SET Balance=Balance+? WHERE id=?`, then `clearSelectCache('user')`. Withdraw must never be a negative `addBalance()`.
- **`deductBalance($user,$amount)`** (`function.php:2124-2135`): `$amount<=0` returns `true` **without writing** (zero-deduct is a phantom success — callers must not log a zero row for it). Floor: regular user min balance `0`; `agent='n2'` min = `-maxbuyagent` if `maxbuyagent!=0` else `null` (unbounded, SQL `(? IS NULL OR Balance-?>=?)`). Returns `rowCount()===1`. Zeroing a regular user (deduct exact balance) therefore succeeds and lands exactly on the floor — this is the `direction:'zero'` mechanism (Task 9), not a direct `Balance=0` write.
- **`admin_manual_balance_add(string $targetId,int $amount,string $reason,string $actorId): array`** (admin.php:176-216, **admin.php-only** — R2 extracts to `function.php`): own transaction if none; `SELECT Balance FROM user WHERE id=? FOR UPDATE` (missing → exception/`code:error`); overflow guard `before+amount>2147483647` → rollback `code:overflow`; inserts `Payment_report(id_user,id_order,time,price,payment_Status='paid',Payment_Method='add balance by admin',id_invoice=NULL,reconciled='manual')` with `id_order=bin2hex(random_bytes(5))` (10 hex chars, returned as `ref`) and `time`=`Y/m/d H:i:s` Asia/Tehran; then `addBalance()`; then `log_balance_change(target, +amount, before, after, 'manual', reason, actorId, ref)`. Returns `{ok,code,after,ref}`.
- **`admin_manual_balance_deduct(...)`** (admin.php:221-260, admin.php-only): symmetric; `SELECT * … FOR UPDATE`; `deductBalance(lockedUser,amount)` false → rollback `code:not_enough` (**no** Payment_report row, **no** BalanceLog on failure); inserts `Payment_report(…,'paid','low balance by admin',NULL,'manual')`; `log_balance_change(target, -amount, before, after, 'manual', reason, actorId, ref)`. Note: failure leaves **no audit row in either table** — miniapp must still emit its supplemental `logApiRequest` (R10) for attempted money ops.
- **`admin_manual_payment_credit(string $paymentId,int $amount,string $reason,string $actorId,bool $allowDuplicateOverride=false)`** (admin.php:267-~338, admin.php-only): caller owns the `mirza_receipt_gate` lock (function never acquires it). Inside own-or-existing TX: (1) `receipt_paid_gate(paymentId, allowDuplicateOverride, '')` not allowed → rollback `code:duplicate`; (2) claim `UPDATE Payment_report SET payment_Status='paid', reconciled='manual' WHERE id_order=? AND (bottype IS NULL OR bottype='') AND (reconciled IS NULL OR reconciled='' OR reconciled='held_limit') AND payment_Status NOT IN ('paid','reject','rejected','expire') AND (refunded_at IS NULL OR refunded_at='')` — `rowCount!==1` → `code:already`; (3) if override && gate flagged: `receipt_record_override(paymentId,actorId,'',true)` false → rollback `code:duplicate`; (4) lock payer `SELECT Balance … FOR UPDATE`, overflow guard as above, `addBalance(payer,amount)`, `log_balance_change(payer,+amount,before,after,'manual',reason,actorId,paymentId)` — **existing Payment_report row is claimed, not inserted** (this is the difference from `admin_manual_balance_add`). Amount-mismatch logReason composition happens in the caller (admin.php:5297-5307): if `normalize_non_negative_amount(payment.price)!==amount`, reason becomes `"<amount> vs <expected> | <reason>"` (number_format both) then 255-clamped. Returns `{ok,code,after,user_id}`.
- **`admin_payment_is_main_bot(array $payment): bool`** (admin.php:51-54, admin.php-only): `trim(bottype)===''`. Every receipt/money branch below gates on it (agent-bot payments are refused in the main bot).
- Task 9 naming settlement (no overlap): `admin_user_balance_adjust` = bot add/withdraw wizard (`addbalanceuser_/lowbalanceuser_`, admin.php:4463/4505 → shared reason step `manual_balance_reason` :5206 action `add|deduct`); `admin_balance_manual_credit` = manual credit **with mandatory reason against a Payment_report** (`addbalamceuser_` :5101 → `addbalancemanual` :5171 → `manual_balance_reason` action `payment`, reason required non-empty after trim, ≤255). Plain add **does** insert its own `add balance by admin` Payment_report row (above); payment-credit **claims** the pre-existing receipt row instead of inserting. Do not conflate the two.

### I.2 User sentinels (Task 10) — exact columns/values

| Op | Bot branch | Write (verbatim) | Notify/other |
|---|---|---|---|
| Block | `banuserlist_/blockuserfake_` prompt admin.php:4547; `acceptblock_` admin.php:4567 | `user.User_Status='block'` (target); `user.Processing_value=<target id>` on actor; guard: already `block` → abort | report-channel message if `setting.Channel_Report` set; step→`adddecriptionblock` |
| Block description | step `adddecriptionblock` admin.php:4562 | `user.description_blocking=<free text>` for `Processing_value` target | — |
| Unblock | `unbanuserr_` admin.php:4602 | guard `User_Status='Active'` → abort (not blocked); `user.User_Status='Active'`; `user.description_blocking=' '` (**single space**, not empty) | notify target + report channel |
| Verify | `verify_` admin.php:4591 | `user.verify='1'` | notify target `verifiedByAdmin` |
| Unverify | `unverify-` admin.php:4596 | `user.verify='0'` | admin only |
| Confirm phone | `confirmnumber_` admin.php:4631 | `user.number='confrim number by admin'` (**verbatim, sic** — accepted-phone sentinel; `roll_Status` is a separate 1/0 display field in show_info, not written here) | admin only |
| Zero (per-user btn) | `zerobalance-<id>` admin.php:9068 | `user.Balance='0'` direct — **no BalanceLog, no Payment_report** (bot shortcut; miniapp `direction:'zero'` must instead deduct through the deduct path so a log row exists — Task 9/10 deviation to record in code) | admin only |
| Channel exemption | `confirmchannel-<id>` admin.php:9059 | guard `user.joinchannel='active'` → abort; `user.joinchannel='active'` | Phase 2 `admin_channels_*`, not `admin_user_verify` (different column) |
| Card visibility | `showcarduser-/carduserhide-` admin.php:6918/6923 | `user.cardpayment` 1/0 (displayed in show_info as shown/hidden, :3116-3119) | no frozen Phase 1 endpoint — §A classifies Phase 2 `admin_card_settings_*` domain (same `user.cardpayment` column as batch rows :10878/:10881); Task 10 must not invent it inside block/verify |

Panel twin (same sentinels): `panel/user_action.php:42/52` block/unblock write identical `User_Status` values and first normalize legacy lowercase `'active'→'Active'` (:36-37) — miniapp handlers should tolerate/normalize the same legacy value on read.

### I.3 Change-location limit per user (Task 10)

- Column: **`user.limitchangeloc`** (integer count of location changes already used). Per-user set: `changeloclimitbyuser_<id>` (admin.php:10691 entry, `savedata id_user`) → step `getlimitchangenewbyuser` (:10696): digits-only validated, `update user.limitchangeloc=<text> WHERE id=<target>` (:10707).
- Global caps (Phase 2 `admin_settings_*`, not per-user): `setting.limitnumber` JSON `{all,free}` (admin.php:10663 `limitchangeall`, :10673 `limitfreechangefree`); feature gate `setting.statuslimitchangeloc` (`'1'` shows the per-user button, :3098; drawn from keyboard feature map `changeloc`).
- Reset-all (Phase 2): `reasetchangeloc` (admin.php:10688) → `UPDATE user SET limitchangeloc='0'` (all rows).
- Behaviour when enforced (user bot, `index.php:2570-2624,2806-2807`): if `statuslimitchangeloc==1` and `user.limitchangeloc > limitnumber.all` → blocked; remaining free = `limitnumber.free - user.limitchangeloc`; remaining all = `limitnumber.all - user.limitchangeloc`; on a successful change-location, `limitchangeloc` increments by 1. So the column is a **counter**, the set endpoint writes the counter directly (admin override semantics: setting it *is* the new used-count), and `limit:int>=0` in the frozen payload writes this column verbatim. DTO: `AdminUserDetail` may expose `limitchangeloc` (real column, verified).

### I.4 Hide-panel — three distinct storages (Task 10 must not conflate)

1. **Per-panel, per-user:** `marzban_panel.hide_user` (TEXT JSON list of user ids, `db/tables/marzban_panel.php:54`). Write: `getuserhide` (admin.php:9111-9125) appends `<user id text>` (digits-validated) to the JSON list for the panel in actor `Processing_value`; `getuserhideforremove` (:9130-9156) removes it. Read: `keyboard.php:927,948,981,999,1015,1035` and `index.php:3435,3990` skip a panel for a user whose id is in `hide_user`; miniapp twin `mini_panel_visible()` (`api/miniapp.php:191-205`, also hides from guest id `0` when list non-empty) and `panelHiddenForTier` for tier lists. **This is the storage behind frozen `admin_user_hide_panel`** — but the frozen payload `{target_user_id, hidden}` cannot name the panel: Task 10 must additionally require `panel_name` (already reserved in the M11 GET parser, plan Task 6) for POSTs, or record a deviation. `hidden=true` appends (idempotent, no duplicates in bot list semantics — bot appends unconditionally on each call; miniapp should dedupe), `hidden=false` removes.
2. **Per-agent-bot, panel-name list:** `botsaz.hide_panel` (JSON list of panel names for the agent/seller bot owner; `db/tables/botsaz.php:11`). Write: `hidepanel_<agentId>` wizard (admin.php:10709 entry → `getpanelhidebotsaz` :10717 appends panel-name text, dedupe-guarded; `removehide_`/`getremovehidepanel` :10730/:10756 removes). Read in agent-bot contexts (e.g. `function.php:6232` product `hide_panel` is storage #3, not this; agent bot keyboard filters by `botsaz.hide_panel`). Classified Phase 2 `admin_agents_*` — **not** `admin_user_hide_panel`.
3. **Per-product:** `product.hide_panel` (TEXT JSON, default `'{}'`). Write: admin.php:11013-11037 (`getlistpanel` append selected panel, `deleteAllHiddenPanels` resets `'{}'`); read `api/miniapp.php:1104-1111,2129`, `function.php:6232-6234` (skip product row when its location is in the list). Phase 2 `admin_products_*`.
Also tier hiding: `hidePanelForTier` (admin.php:9158) writes tier-scoped panel hiding consumed via `panelHiddenForTier()` — Phase 2 `admin_panels_*`. `AdminUserDetail` hide state: expose storage #1 only as derived per-panel data (panel_name-scoped); there is no single per-user boolean column — record `null`/derived in Task 8 DTO per plan note, with this paragraph as the reason.

### I.5 Affiliates remove (Task 10) — exactly what changes

Schema: `user.affiliates` = referrer user id (`'0'` = none), `user.affiliatescount` = denormalized referral count on the referrer.
- `removeaffiliate-<targetId>` (admin.php:4731, detach one user): load target, load parent `user2 = user[target.affiliates]`; `user2.affiliatescount := intval(user2.affiliatescount)-1`; `target.affiliates := '0'`. (No floor guard in bot — count can go negative on inconsistent data; miniapp should clamp at 0 and record the deviation.)
- `removeaffiliateuser-<id>` (admin.php:4739, delete all referrals of one referrer): `user.affiliatescount='0' WHERE id=<id>`; `user.affiliates='0' WHERE affiliates=<id>` (bulk detach of every referred user).
Frozen `admin_user_affiliates_remove {target_user_id} → {affiliatescount}` = the **second** operation (target = referrer; return its count, now 0). The first (single-detach) has no frozen endpoint — §A maps :4731 to **Phase 2 `OUT:deferred` (no frozen payload)**, not to the frozen endpoint, so Task 10 implements the bulk semantics only and does not silently implement single-detach.

### I.6 `sendmessageuser_` direct DM (Task 10, admin.php:1814-1870)

Entry `sendmessageuser_<id>` (:1814): `savedata("clear","iduser",<id>)` → actor `Processing_value` JSON context; prompt; step→`sendmessagetext`. Step `sendmessagetext` (:1819): photo → `savedata type=photo, photoid, text=caption`; else `type=text, text=<message text>`; step→`sendmessagetid`. Step `sendmessagetid` (:1831): parses actor `Processing_value` JSON; reply-allow flag must be digits (`ctype_digit`, else re-prompt); if `intval(text)==1` send with inline `Responseuser` reply button, else send without; delivery is `sendmessage(iduser, "messageFromAdminAlt:"+text)` or `telegram sendphoto(chat_id=iduser, photo=photoid, caption=…)` — **direct Telegram delivery to the target, no DB row written** (no message log table in this flow). Miniapp `admin_user_send_message {target_user_id,text≤4096} → {sent:true}` therefore: text-only (photo variant has no frozen payload — record as unsupported in Phase 1, bot photo path remains bot-only), no storage, no reply-button variant. Target-existence check (404) is miniapp-added per frozen pattern.

### I.7 Extend (Task 11) — full bot clone (R4), admin.php:9448-9584

- Entry `extendadmin_<id_invoice>` or text containing `/extend ` (:9448): load invoice by `id_invoice` (missing → abort `renewError`); `ManagePanel->DataUser(Service_location,username)`; `status=='Unsuccessful'` → abort (no writes). Actor side-storage: `user.Processing_value_one=<id_invoice>`, `savedata(id_invoice)`; step→`gettimecustomvolomforextendadmin` (ask volume).
- `gettimecustomvolomforextendadmin` (:9475): volume text `ctype_digit` validated → `savedata volume=<text>`; step→`getvolumecustomuserforextendadmin` (ask days). (Step names are swapped vs semantics — volume is collected first.)
- `getvolumecustomuserforextendadmin` (:9487): days `ctype_digit`; builds `$prodcut` (`name_product`=invoice's, `note=''`, `price_product=0`, `Service_time=<days text>`, `Volume_constraint=<saved volume>`) and **intermediately overwrites the invoice**: `update invoice name_product, price_product=0, Volume=<volume>, Service_time=<days>` (:9500-9503) *before* confirmation; step→`home`; confirm button `confirmserivceadmin-<id_invoice>`.
- `confirmserivceadmin-<id_invoice>` (:9521): reload invoice + panel row `marzban_panel[name_panel=Service_location]` (either missing → abort). **Status allowlist (exact):** `invoice.Status ∈ {active,end_of_time,end_of_volume,sendedwarn,send_on_hold}` (case-sensitive `in_array` on raw value, :9539) else abort `renewError`. Panel call **exact shape**: `$ManagePanel->extend($marzban_list_get['Methodextend'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $nameloc['username'], 'custom_volume', $marzban_list_get['code_panel'])` (:9544) where Volume/Service_time come from the **invoice row as intermediately updated**, `Methodextend`+`code_panel` from the panel row. Failure (`!is_array` or `status==false`) → report-channel error, invoice stays intermediately overwritten (bot wart — miniapp clone must restore or keep? R4 says clone fully; Task 11 records this explicitly: on panel failure the intermediate Volume/Service_time/price writes are **not** rolled back in bot. **DECISION REQUIRED (planned-amendment (6) above, before Task 11 dispatch):** R4 full-clone pole keeps the intermediate writes on panel failure (bot behaviour), whereas Plan 1 Task 11's frozen expectation is 502 with no local change claimed on panel failure; the controller must settle rollback vs clone before Task 11 — this inventory does not decide, and Task 11 must not silently inherit either pole.)
- On success: `INSERT IGNORE INTO service_other(id_user,username,value,type,time,price,output,status)` with `id_user=<acting admin Telegram id ($from_id)>`, `username`=invoice username, `value="<Volume>_<Service_time>"`, `type='extend_user_by_admin'`, `time=date('Y/m/d H:i:s')`, `price=0`, `output=json_encode($extend result)`, `status='paid'` (:9560-9573); then `invoice.Status='active'` (:9574). Frozen return `{id_invoice,status:'active'}` sources status from this write. Set-vs-add: **absolute set** — submitted volume_gb/days replace `Volume`/`Service_time` (additive semantics live in the panel `extend` method itself, driven by `Methodextend`).

### I.8 Disable — two different flows (Task 11; do not merge)

1. **Single-invoice toggle (frozen `admin_service_disable`):** `changestatusadmin_<id_invoice>` (admin.php:10905) prompt: `DataUser` guards — `on_hold` → abort `notConnectedCannotChange`; `Unsuccessful` → abort; panel `active` → offer disable-confirm, else offer enable-confirm. `confirmaccountdisableadmin_<id_invoice>` (:10942): **panel first** — `$ManagePanel->Change_status(username,Service_location)`; `status=='Unsuccessful'` → abort, **no DB write**; then re-read `DataUser`; if panel now `active` → `invoice.Status='active'`, else `invoice.Status='disablebyadmin'`. Order is panel→DB, always. (No hide-user write exists in this flow.)
2. **Queued per-user all-configs toggle (no frozen payload):** `activeconfig-<user_id>` (:9089) sets `user.checkstatus='1'`; `disableconfig-<user_id>` (:9098) sets `user.checkstatus='2'`; both abort when `checkstatus!=0` (busy). Consumer is cron: `cronbot/disableconfig.php:15-38` picks users `checkstatus='2'` (max 10/random), for each invoice in `{active,end_of_time,end_of_volume,sendedwarn,send_on_hold}`: `DataUser` (unreachable → skip, no blind flip); if panel `active` → `Change_status` (panel-synced only if not `Unsuccessful`, then `bustPanelDataCache`); if synced → `invoice.Status='disablebyadmin'`; user with no matching invoices gets `checkstatus='0'`. Mirror `cronbot/activeconfig.php` for `'1'`→ panel `disabled`→`Change_status`→`invoice.Status='active'`, invoice set `{disablebyadmin}`. §A maps both queued branches to **Phase 2 `OUT:deferred` (no frozen payload)**: frozen payload is single-`id_invoice`; the queued variant needs `target_user_id` and is **not** in the frozen contract — Task 11 implements flow 1 only, flow 2 stays deferred Phase 2 unless the controller amends the payload.

### I.9 Remove family (Task 12) — DataUser prechecks, claim, rollback, refund, hard delete

Common precheck vocabulary: `$ManagePanel->DataUser(panel,username)` returns array with `msg|status|data_limit|expire|used_traffic|online_at|sub_updated_at|subscription_url`.
- **`removeservice-<id_invoice>`** (admin.php:4744, frozen `admin_service_remove`): loads invoice (`$username` cap is actually id_invoice); `DataUser` read **result ignored**; `RemoveUser` unconditional (result ignored); `update invoice.status='removebyadmin'` unconditional. Bot has **no** status allowlist, M4 gate, or claim here. Miniapp per R5 keeps the safer M4 predicate + refundable-set conditional UPDATE (documented deviation from this branch).
- **`removeserviceandback-<id_invoice>`** (admin.php:4753, frozen `admin_service_remove_refund`) exact order:
  1. Invoice missing → abort `order.notFound`.
  2. **Refundable set (exact):** normalized `strtolower(trim(Status)) ∈ {active,end_of_time,end_of_volume,sendedwarn,send_on_hold,disablebyadmin}` (:4760-4762) else abort `alreadyDeleted`.
  3. **DataUser prechecks (pre-transaction, :4766-4774):** `!is_array(DataUser) || msg==='User not found'` → abort `userNotFound`; `status=='Unsuccessful'` → abort `errorOccurred`. No writes yet.
  4. Refund amount: `normalize_non_negative_amount(price_product)`; null → abort. (Full price — no pro-rata here.)
  5. TX claim (:4785): `UPDATE invoice SET Status='removebyadmin' WHERE id_invoice=? AND Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold','disablebyadmin')` — **`rowCount!==1` → rollback + abort. This bot claim has NO `bottype` predicate** (fact recorded per R5; miniapp keeps bottype scoping per spec §8/`admin_permission_refund_regression` as planned deviation). `clearSelectCache('invoice')`.
  6. `RemoveUser` **inside** the TX; result `status=='Unsuccessful'` (only) → **rollback** (claim undone, no refund) + abort. Other failure shapes do not roll back in bot.
  7. Lock payer `SELECT Balance … FOR UPDATE`; overflow `>2147483647` → rollback; `addBalance(payer, refundAmount)`; if `refundAmount>0`: `log_balance_change(payer,+refund,before,after,'refund','Service removed and refunded by administrator',actor=<admin from_id>,ref=<id_invoice>)`; commit. Notify payer + admin.
- **`removefull-<id_invoice>` / `confirmremovefulls-<id_invoice>`** (admin.php:10966/10979, frozen `admin_service_hard_delete`): first branch renders confirm only. Confirm: `DELETE FROM invoice WHERE id_invoice=?` — **no panel call, no status check, no refund in bot** (panel-orphaning variant). Miniapp per spec §B.4 must panel-first (always `RemoveUser`, M4 proceed conditions, 502 keeps row) — recorded deviation; return `{deleted:true}` (R5), cache-bust after successful delete.

### I.10 Cancel-service remove-requests (Task 13, R3 = bot semantics)

- **Storage:** table `cancel_service(id_user, username, description, status)` — keyed by **`username`** (not `id_invoice`): `select cancel_service WHERE username=<invoice.username>` (admin.php:6438,6461,6546). Creation (user side, index.php:3275-3278): `INSERT IGNORE INTO cancel_service VALUES(from_id, invoice.username, '0', 'waiting')`, guarded by one-waiting-per-user (`index.php:3260`) and one-request-per-username count (:3244). Status values: **`waiting`** (pending) → **`accept`** | **`reject`** (terminal; both decide branches abort with `alreadyReviewed` when status is already accept/reject).
- **Addressing (R3):** frozen payload carries `id_invoice`; handler resolves `invoice.username` server-side, then looks up `cancel_service` by username. Response includes credited amount (`{status, refunded}` — Task 13 amends frozen `{status}` accordingly).
- **Approve, pro-rata (default):** `remoceserviceadmin-<id_invoice>` (admin.php:6458): guards (already-reviewed; `DataUser msg=='User not found'` → abort :6478; unlimited `data_limit==null && expire==null` → abort `cannotDeleteUnlimited` :6483); extras sum `SUM(price) FROM service_other WHERE username AND type NOT IN ('change_location','extend_user') AND COALESCE(status,'') NOT IN ('unpaid','failed')` (:6474); remainder branches (:6488-6520): `on_hold` → full `price_product`; time-only (`data_limit==null`): `((expire-now)/86400) * (price_product/Service_time + extras)`; volume-only (`expire==null`): `volumeleft_fraction * (price_product+extras)` where fraction=`(data_limit-used)/data_limit` in GB; both: `timeleft_fraction * volumeleft_fraction * (price_product+extras)`; each `intval()`-ed (:6521, the formulae at admin.php:6493-6516 are the normative pro-rata — port them, including the `+intval(extras)` placement difference between time-only and volume branches). Credit: **direct** `user.Balance := Balance + pricelast` via read-modify-write `update()` (:6523-6525) — **no BalanceLog, no addBalance** in bot (miniapp under R3 keeps bot crediting path but must addBalance+log per money rules — record deviation; amount identical). Then `RemoveUser`, `cancel_service.status='accept'` by username, `invoice.status='removebyadmin'` **by username** (:6528-6530).
- **Approve, manual amount:** `remoceserviceadminmanual-<id_invoice>` (admin.php:6542): `RemoveUser` + `cancel_service accept` + `invoice removebyadmin`(by username) happen **before** amount entry; step `getpricebackremove` (:6563) takes `ctype_digit` text and direct-credits `user.Balance += <text>` (:6570-6571, also no BalanceLog). Frozen `refund:bool` maps: `decision=approve && refund=true` → pro-rata path; manual-amount variant needs an `amount?` scalar (R3 amendment — Task 13 adds optional `amount` int; when present use manual path semantics but credit-first-then-accept ordering must be made atomic in miniapp: validate amount before RemoveUser, unlike bot).
- **Reject:** `rejectremoceserviceadmin-<id_invoice>` (admin.php:6435) + step `descriptionsrequsts` (:6451): `cancel_service.status='reject'`, `cancel_service.description=<admin free text>` by username; notify invoice owner. No panel/DB service changes.
- List DTO for `admin_remove_requests`: rows are `cancel_service WHERE status='waiting'` joined to latest invoice by username → `{id_invoice, username, id_user, description, status, time?}` (cancel_service has no time column in the insert above — DTO time is `null` unless schema shows one; Task 13 verifies against `db/tables/cancel_service.php` and records drops).

### I.11 Receipts (Task 14) — root `admin.php` flows

- **Pending list predicate (exact):** `Payment_report.Payment_Method='cart to cart' AND payment_Status='waiting' AND (bottype IS NULL OR bottype='')` (admin.php:9304). Waiting value is **`waiting`**; stats pending count uses `payment_Status='waiting'` unscoped (Task 7). R8: `admin_receipts_list` adds optional `receipt_id` (=`id_order`) filter on top of this predicate.
- **Lock:** `receipt_lock_acquire('mirza_receipt_gate',5)` (`lib/receipt_dedupe.php:906`, MySQL `GET_LOCK`); returns bool. **Lock-failure behaviour (bot, all three flows): proceed anyway** — `$receiptGateLockHeld=false`, gate+claim still run, `finally` releases only if held (admin.php:2297/2415, 2474/2533, 5309/5312). R8: mirror this; do **not** invent a 409. Safety then rests on `receipt_paid_gate` + claim predicates.
- **Gate:** `receipt_paid_gate(orderId, overrideAuthorized, ownerBottype='')` (`lib/receipt_dedupe.php:974`) returns `{allowed,code,match,flagged}`; **fail-open on load error** (`allowed=true,code='error'` :978) — record, clone as-is. Not allowed → duplicate warning flow: prior-row preview (`receipt_send_prior_preview`), keyboard offers `dup_override_<id>` (deliver path) / `dup_override_credit_<id>` (wallet path) + `reject_pay_<id>`; no claim, no credit.
- **Confirm (normal):** `Confirm_pay_<id>` (admin.php:2420-2585). Pre-lock guards: row exists; `admin_payment_is_main_bot`; pending-order guard (:2451-2459 — if no linked invoice/service, any other open linked payment for the user blocks with `reviewReceiptsFirst`); terminal guard `payment_Status ∈ {paid,reject,rejected,expire}` or `refunded_at≠''` → abort (:2463). Then lock → `receipt_paid_gate(id,false,'')` → `claimPaymentPaid(id)` (`function.php:2285`: `UPDATE Payment_report SET payment_Status='paid' WHERE id_order=? AND (reconciled IS NULL OR reconciled='') AND (refunded_at IS NULL OR refunded_at='') AND payment_Status NOT IN ('paid','reject','rejected','expire')` — **no bottype predicate here either**, unlike the manual-credit claim) → `DirectPayment(id)` (`function.php:3213`; returns `{ok,code,message}`; internal terminal-status refusal for linked invoice/service ∈ `{removebyadmin,removebyuser,disablebyadmin,disabled,failed,removetime}`, already-active invoice short-circuits to wallet credit+refund-mark). `deliveredOk := result.ok && reconciled≠'held_limit'` (re-read after delivery, :2538-2540). Failure: if not held and not `mirzaPaymentWasRefunded` → `hold_payment_for_review(id,'Admin confirmation failed: …')` (`function.php:2585`: sets `reconciled='held_limit'` where open, notifies admins via `notify_payment_held`, returns `held_limit|delivered|error`); exception from DirectPayment → same hold. Cashback **only** on deliveredOk: `PaySetting chashbackcart != '0'` and not refunded → `addBalance(payer, price*cashbackpct/100)` (:2565-2571). Post-success: `Payment_report.payment_Status='paid'` (redundant write), user `Processing_value_one/tow/four='none'` (:2582-2585), report-channel message.
- **Duplicate override, deliver variant:** `dup_override_<id>` (admin.php:2252-2419): same guards; gate with `overrideAuthorized=true`; `claimPaymentPaid`; `receipt_record_override(id,actor,'',true)` — failure → hold-for-review (`'duplicate override record failed'`) unless refunded; `DirectPayment(id,'images.jpg',true)`; deliveredOk/hold/cashback/post-success identical to Confirm (cashback at :2394).
- **Duplicate override, wallet variant:** `dup_override_credit_<id>` (admin.php:2202) → step `addbalancemanual` amount → `manual_balance_reason` action `payment` with `manual_duplicate_override=true` → under lock `admin_manual_payment_credit(...,allowDup=true)` (§I.1) — credits **wallet by entered amount**, claims row to `paid/manual`, records override inside credit helper. Non-administrator twin (:2244) is a pure denial (miniapp: 403).
- **Deposit override (wallet top-up):** `override_deposit_<id>` (admin.php:5464) gated by `admin_deposit_override_recoverable()` (:60: main-bot, non-manual method, no fingerprint/flag, not refunded, status/reconciled not terminal; `held_limit` reconciled is recoverable) **and** purpose=`topup` (order-purpose → manual-review message only); reason step `override_deposit_reason` (:5517) calls `credit_topup(id,true)` (`function.php:2616`, caller owns lock per its docblock — bot override_deposit_reason does **not** acquire the lock itself) then rewrites the new BalanceLog row `source='manual_override', actor_id, reason` (or inserts a 0-amount manual_override log if none found, :5558-5568).
- **Override-variant decision (see planned-amendment (7) above — DECISION REQUIRED before Task 14):** the three variants above (deliver / wallet-credit / deposit) are distinct bot behaviours; the frozen `admin_receipt_override {amount>0}` payload maps cleanly only onto wallet-credit, so how deliver/deposit map is a controller decision, not settled here.
- **Refund held order:** `refund_held_order_<id>` (admin.php:5367): `admin_payment_refundable()` (:113: main-bot, purpose=order, `reconciled='held_limit'`, not refunded, `payment_Status='paid'`, linked invoice not `active`/service not `paid`); claim `UPDATE Payment_report SET reconciled='refunded', refunded_at=<Tehran now> WHERE id_order AND main-bot AND reconciled='held_limit' AND refunded_at empty AND payment_Status='paid'`; lock payer, overflow guard, `addBalance(price)`, `log_balance_change(...,'refund','Held order payment refunded by administrator',actor,id_order)`, commit; notify payer.
- **Reject:** `reject_pay_<id>` (admin.php:2586): main-bot guard; already `reject|paid` → abort; **immediately** `Payment_report.payment_Status='reject'` (:2618) before reason entry; step `reject-dec` (:2623) then writes **`dec_not_confirmed=<admin text>`** (:2625), notifies payer with reason, report-channel message. (So a reject without completing the reason step still persists status=reject with stale dec — miniapp must write dec in the same request; frozen `reason?` optional maps to bot's required free-text step: absent reason = empty dec write, recorded.)
- **Bulk reject-all:** `removeresid` (admin.php:9332): `payment_Status='reject', dec_not_confirmed='remove_all'` for all waiting cart-to-cart main-bot rows. **Hard delete receipt:** `removeresid_<id>` (admin.php:9585): `DELETE FROM Payment_report WHERE id_order AND main-bot` (proposed Phase 2 `admin_receipt_delete`).
- Idempotency store condition (R8): store **only** on the success/terminal envelope (delivered-ok, or terminal reject/held decision returned as success); a 502-hold stores nothing (retryable with same key). Bot has no idempotency — this is miniapp-layer (M7).

### I.12 Cron (Phase 3)

- `cronstatus_fix` → **`activecron()` exactly one op** (admin.php:7547-7552; `function.php:4343-4357`): if `$domainhosts` empty/non-string → return; `require_once cronbot/jobs.php`; `removeCron("https://$domainhosts/cronbot/")`; `removeCron(__DIR__.'/cronbot/')`; `addCronIfNotExists(mirza_cron_dispatcher_command($domainhosts))`. `cronstatus_refresh` renders status only. Nothing else is bundled into fix (A3).
- Cron *times* are separate settings steps (`settimecornremovevolume`→`setting.cronvolumere`, `setting_on_holdcron`→`setting.on_hold_day`, volume-warn/low-balance alert steps admin.php:6587-7239) → Phase 3 `admin_cron_times_set`. Queued config toggles are consumed by `cronbot/activeconfig.php`/`disableconfig.php` (§I.8).

### I.13 Bot texts (Phase 2, admin.php:11452-11530)

- Entry `bt_edit|<lang>|<key>` (:11462): lang allowlist `fa|en|ru|zh` (else coerced `fa`), `savedata bt_lang/bt_key`, step→`get_new_text`. Open/lang/close branches (:11452-11461) are pure navigation.
- `get_new_text` (:11473-11519): re-validates lang (same allowlist/default) and **key membership** — key must exist in `$textbotlang['bottext']['items']` (`item['key']===bt_key`), else session-expired abort; empty text rejected (stay in step). Storage: `setting.text_edit` JSON decoded map; key split on `.` into `p0.p1`; write `map[lang][p0][p1]=text`; **`'0'` (exact after trim) deletes**: unset leaf, prune empty p0 and lang levels; store `update setting.text_edit = empty?null:json_encode(map,JSON_UNESCAPED_UNICODE)`. No raw-JSON fallback (A4). Post-save emoji preview when text contains `<tg-emoji`.

### I.14 Exports (Phase 3, `panel/export.php` — full record)

- Auth: `require_auth()` + `csrf_check_get()`; PhpSpreadsheet required (500 if missing). Cap **`$maxRows=50000`** (:6) baked into every query `LIMIT`.
- Kinds/queries/headers (verbatim): `payments` — `SELECT id_order,id_user,price,payment_Status,Payment_Method,time,id_invoice,bottype FROM Payment_report ORDER BY time DESC` (headers `id_order,id_user,price,status,method,time,id_invoice,bot` — note `bottype` *is* exported as `bot`); `users` — `SELECT id,username,namecustom,Balance,User_Status,agent,register,limit_usertest FROM user ORDER BY register DESC` (register numeric→`Y/m/d H:i`, Balance→int-string formatter); `invoices` — `SELECT id_invoice,id_user,username,Service_location,time_sell,name_product,price_product,Volume,Service_time,Status,refral,auto_extend,id_payment FROM invoice ORDER BY time_sell DESC` (time_sell formatted, price int-string). `summary` — computed stats sheet (total users, users today, revenue over active-set `{active,end_of_time,end_of_volume,sendedwarn,send_on_hold}`, active-now, revenue today, pending `waiting` count) + `GROUP BY Status` / `GROUP BY payment_Status` count tables.
- **Formula neutralization:** for tabular kinds only (not summary), any string cell starting with `= + - @ \t \r` gets a leading `'` prefix (:111-123).
- Delivery in panel: Xlsx to `php://output`, `Content-Disposition: bot-<kind>-<Ymd-Hi>.xlsx`. Miniapp T2 (spec §B.4 T2; §I.14): server-build same workbook, `sendDocument` to acting admin Telegram id, temp-file delete in `finally`, success `{sent:true,kind,rows}`, failure 502 `export_failed`, nothing stored.

### I.15 Panel-migrate (Phase 3, `panel/panel_migrate.php` — full record)

- **Gate:** `setting.panel_migrate_status==='1'` (`panelMigrateToggleEnabled` :15-23), checked server-side on **every** POST (single :111, bulk :137) after `csrf_check_post()`; off → flash error, no engine call. Toggle writer is `panel/settings.php save_panel_migrate` (:143).
- **Single** (`action=migrate`, :108): params `id_invoice`, `target_code`, optional `same_server_confirmed`; token `bin2hex(random_bytes(16))`; `PanelMigrator->migrate(invoiceId,targetCode,session admin_user,token,{same_server_confirmed})`; phases `done`/`done_source_orphan`/failed with reason map (`panelMigrateReasonText` :25: incompatible_pair, manualsale_blocked, unsupported_type, target_no_inbounds, target_disabled, source_unreadable, duplicate_on_target, on_hold_blocked, status_blocked, same_server_requires_confirm, in_progress).
- **Bulk dry-run** (`bulk_dry_run`, :143): `bulkDryRun(from,to,rebuild_from_invoice)` only.
- **Bulk run** (`bulk_run`, :191): source panel name resolved from `marzban_panel.code_panel=from_code`; rows `invoice WHERE Service_location=<name> ORDER BY time_sell ASC,id_invoice ASC`; cursor = last `id_invoice` of previous batch (`next_cursor` POST), batch size **20** (:220); `batch_id` generated hex16 if empty; per item `migrate(id,to_code,admin,newToken,{rebuild_from_invoice,same_server_confirmed,batch_id})`; results `{id_invoice,phase,reason,ok}`; batch report to `Channel_Report` with done/failed counts (:252-256).
- **Bulk retry** (`bulk_retry`, :149): audit = latest `service_other type='panel_migrate'` row per invoice within `batch_id` (latest wins, crashed `started` retried); skip `done|done_source_orphan`; per-item token reused from audit (else new); **auto-rebuild** when audit `source_removed` (counts `pmBulkAutoRebuild`).
- **Notifier** (`panelMigrateMakeMigrator` :45-89): per migrated user — lang from `user.lang` (file exists else `fa`), template `users.panelMigrated.notice` sprintf `(to_panel, remaining_bytes?formatBytes:unlimitedShort, expire?locale_date:unlimited, subscription_url)` via `sendmessage(id_user)`; plus report-channel line `panel.panelMigrateReportLine` (fa). Miniapp adaptation: same notifier, acting admin is the operator identity instead of `$_SESSION['admin_user']`; `PanelMigrator` manualsale-pair block (`panels/PanelMigrator.php:66-67`) still applies to migration only.

### I.16 Lookups, per-panel inspection, stats (Tasks 7/8/11)

- **User lookups:** by id (`manageuser_/updateinfouser_//user //id/show_info`, admin.php:2996 — `rowExists(user.id)`), by phone (`number` exact — folded into `admin_users_list phone?` per M11/frozen), by UUID (panel subscription UUID search in per-panel inspection below — folded into `admin_users_list uuid?`/detail per frozen; bot equivalent is the panel `DataUser`/config search keyed by panel username/UUID, admin.php:5912 block + `getusernameinfo` location flow in `keyboard.php:931`). There is no standalone bot "search by phone/UUID" admin menu branch — the frozen lookups are miniapp-side folded filters on the same user/invoice rows; recorded so Task 8 does not hunt for a bot branch that does not exist.
- **Receipt lookup:** by `id_order` — bot branches `viewpaymentuser_` (:4635, by user), `showinfopay_` (:9338, by id_order + duplicate fields), `manageuser_` payment keyboard. R8: `admin_receipts_list` gains optional `receipt_id` filter (exact `id_order` match, main-bot scoped list predicate relaxed only by id — Task 14 records predicate choice).
- **Per-panel user inspection / service detail:** `manageinvoice_<id_invoice>` block (admin.php:5912-6117): invoice search by `username LIKE / note LIKE` (list mode) or exact invoice→username (detail mode); detail adds live panel `DataUser` (status label map incl. `deactivev→disabled`, expire/data_limit/used_traffic/subscription_url/sub_updated_at, percent-used), `service_other` history for username (`status='paid' OR NULL`) with type labels (`extend_user,extend_user_by_admin,extra_user,extra_time_user,transfertouser,extends_not_user,change_location,gift_time,gift_volume`), and action buttons (extend, config, changestatusadmin). Inline-query twin (admin.php:9592 `if`, not in 786): same search over active-set invoices `LIMIT 50` across username/note/Volume/Service_time → Phase 1 `admin_services_list q`.
- **Stats:** `stat_all_bot` + time-filter callbacks (`hoursago_stat…month_current_stat,view_stat_time` + steps `get_time_start/end`, admin.php:760-950) aggregate via `admin_period_stats()` (:358: order counts/sums excluding `Unpaid` and test-service name, service_other extend/extra/change_location sums, new-user counts). Frozen `admin_stats_overview` (Task 7) is the fixed-shape subset `{users,orders,revenue,pending_receipts,services_active}`; the bot's custom-range/custom-filter variants are the same domain with extra scalars — Phase 1 handler may accept optional range scalars without new actions (recorded choice; no extra frozen action invented).

### I.17 Credential inventory (§B.3 — write-only, per-domain source fields)

- Gateway credentials (`PaySetting` rows): cart-to-cart `CartDirect` (card number, admin.php:5081 step + `panel` card settings), plisio api, nowpayments api (`apinowpayment` :3295), aqayepardakht merchant (:3313), zarinpal merchant (:3322), variza token+webhook secret (:3331/3340), iranpay1-4 api/endpoint/merchant steps (:7070-7130, :8281-8315, :11419 floypay), ternado api (:7139), star/nowpayment education+limits (non-secret limits Phase 2; education media Phase 2), wallet address (:8272) — all `[CREDENTIAL]` in §A/§B. Credential **write** steps are Phase 3 (policy at inventory head); the iranpay entry row :8281 is Phase 2 read/entry with no credential write in that row (write is :8286). Ranges/min/max/fees/cashback/toggles beside them are non-secret Phase 2.
- Panel credentials (`marzban_panel`): `url_panel` (`add_link_panel`/`GeturlNew`), `password_panel` (`add_password_panel`/`GetpaawordNew`), `secret_code` (write step `getuuidadmin` admin.php:3624 — Phase 3), plus panel username steps coupling to them (`add_username_panel` :1005 — Phase 3) — Phase 3. Wizard entry steps with no credential write in the row (`add_name_panel` :961, type routing :997) stay Phase 2. `name_panel/type/agent/status/prices/limits/inbounds` are non-secret Phase 2.
- Bot credentials: `botsaz.bot_token` (`gettokenbot` :9953 token-collection step and createbot insert :9969 — both Phase 3 credential writes) + `botsaz.webhook_secret` + `reWebhookAgentBots` (:11038) — Phase 3 (`admin_agents_*` Phase 2 covers existence/prices and the :9941 createbot entry row, which is entry/no credential write in that row; token collection/insert is Phase 3 credential). Main bot key: no surface (§B.3). Web-panel `admin.password` and OIDC `oidc_client_secret` (`panel/settings.php:77-79`) are panel-only credentials — OUT rows in §C, never miniapp-readable.



## §A — `admin.php` (786 rows, one per `elseif`)

| # | Surface file:line | Bot trigger | Semantics (reads/writes/calls in block head) | Miniapp endpoint / OUT(reason) | Phase |
|---|---|---|---|---|---|
| 571 | `admin.php:571` | `callback:admin` | activecron() — opening the bot admin menu also runs activecron() as a side effect (:579); miniapp admin entry must NOT auto-fix cron (explicit Phase 3 admin_cron_fix only) | `OUT:bot-menu-navigation (admin/back menu rendering, no data op)` | 1 |
| 594 | `admin.php:594` | `text:Admin.backAdminBtn` | step->home | `OUT:bot-menu-navigation (admin/back menu rendering, no data op)` | 1 |
| 605 | `admin.php:605` | `callback:hide_mini_app_instruction` | update user.hide_mini_app_instruction | `OUT:self-service UI preference (acting admin's own user.hide_mini_app_instruction='1'; no target data, no miniapp counterpart)` | 1 |
| 616 | `admin.php:616` | `text:Admin.backMenuBtn` | select marzban_panel; step->home | `OUT:bot-menu-navigation (admin/back menu rendering, no data op)` | 1 |
| 628 | `admin.php:628` | `($backmenu_paneltype == "Manualsale")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `OUT:bot-menu-navigation (admin/back menu rendering, no data op)` | 1 |
| 633 | `admin.php:633` | `(isset($backmenu_menus[$backmenu_step]))` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `OUT:bot-menu-navigation (admin/back menu rendering, no data op)` | 1 |
| 639 | `admin.php:639` | `text:Admin.channel` | step->addchannel | `admin_channels_*` | 2 |
| 642 | `admin.php:642` | `step:addchannel` | savedata(Processing_value); step->getremark | `admin_channels_*` | 2 |
| 646 | `admin.php:646` | `step:getremark` | savedata(Processing_value); step->getlinkjoin | `admin_channels_*` | 2 |
| 650 | `admin.php:650` | `step:getlinkjoin` | INSERT INTO channels; step->home | `admin_channels_*` | 2 |
| 695 | `admin.php:695` | `text:Admin.channel` | step->removechannel | `admin_channels_*` | 2 |
| 698 | `admin.php:698` | `step:removechannel` | DELETE FROM channels; read channels; step->home | `admin_channels_*` | 2 |
| 704 | `admin.php:704` | `callback:addnewadmin` | step->addadmin | `admin_accounts_*` | 2 |
| 707 | `admin.php:707` | `step:addadmin` | update user.Processing_value; step->getrule | `admin_accounts_*` | 2 |
| 716 | `admin.php:716` | `step:getrule` | INSERT INTO admin (generated unusable password hash, no entered credential — accounts CRUD is Phase 2 per spec §B.4); step->home **[CREDENTIAL §B.3 write-only]** | `admin_accounts_*` | 2 |
| 741 | `admin.php:741` | `callback~/limitusertest_(\w+)//` | update user.Processing_value; step->get_number_limit | `admin_settings_*` | 2 |
| 746 | `admin.php:746` | `step:get_number_limit` | update user.limit_usertest; step->home | `admin_settings_*` | 2 |
| 750 | `admin.php:750` | `text:Admin.getlimitusertest` | step->limit_usertest_allusers | `admin_settings_*` | 2 |
| 753 | `admin.php:753` | `step:limit_usertest_allusers` | update user.limit_usertest; update setting.limit_usertest_all; step->home | `admin_settings_*` | 2 |
| 758 | `admin.php:758` | `text:keyboard.channelSettings` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_channels_*` | 2 |
| 760 | `admin.php:760` | `callback:stat_all_bot` | select user; select marzban_panel; select invoice; read user; read invoice; read service_other; read Payment_report | `admin_stats_overview` | 1 |
| 844 | `admin.php:844` | `callback:hoursago_stat` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_stats_overview` | 1 |
| 848 | `admin.php:848` | `callback:yesterday_stat` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_stats_overview` | 1 |
| 854 | `admin.php:854` | `callback:today_stat` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_stats_overview` | 1 |
| 860 | `admin.php:860` | `callback:month_old_stat` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_stats_overview` | 1 |
| 868 | `admin.php:868` | `callback:month_current_stat` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_stats_overview` | 1 |
| 876 | `admin.php:876` | `callback:view_stat_time` | step->get_time_start | `admin_stats_overview` | 1 |
| 879 | `admin.php:879` | `step:get_time_start` | savedata(Processing_value); step->get_time_end | `admin_stats_overview` | 1 |
| 887 | `admin.php:887` | `step:get_time_end` | read invoice; read service_other; read user; step->home | `admin_stats_overview` | 1 |
| 951 | `admin.php:951` | `text:Admin.btnKeyboard` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panels_*` | 2 |
| 953 | `admin.php:953` | `callback~/^typepanel#(.+)$//` | savedata(Processing_value); step->add_name_panel | `admin_panels_*` | 2 |
| 961 | `admin.php:961` | `step:add_name_panel` | savedata(Processing_value); step->add_link_panel **[CREDENTIAL §B.3 write-only]** — entry/no credential write in this row (panel name only; credential steps :985/:1005/:1009 are Phase 3) | `admin_panels_*` | 2 |
| 985 | `admin.php:985` | `step:add_link_panel` | savedata(Processing_value) **[CREDENTIAL §B.3 write-only]** — credential fields in block → Phase 3 (§B.3) | `admin_panels_*` | 3 |
| 997 | `admin.php:997` | `(in_array($paneltype, ["WGDashboard", "x-ui_single", "mirza_agent", "rebecca", "nexora", "wg_mate"], true))` | savedata(Processing_value); step->add_password_panel; step->add_username_panel **[CREDENTIAL §B.3 write-only]** — routing entry, no credential write in this row (credential steps :985/:1005/:1009 are Phase 3) | `admin_panels_*` | 2 |
| 1005 | `admin.php:1005` | `step:add_username_panel` | savedata(Processing_value); step->add_password_panel **[CREDENTIAL §B.3 write-only]** — panel-username (credential-coupled) step → Phase 3 (§B.3, §I.17) | `admin_panels_*` | 3 |
| 1009 | `admin.php:1009` | `step:add_password_panel` | savedata(Processing_value) | `admin_panels_*` | 3 |
| 1014 | `admin.php:1014` | `callback:systemsms` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panels_*` | 2 |
| 1042 | `admin.php:1042` | `callback~/^typeservice-(\w+)//` | savedata(Processing_value); step->home | `admin_broadcast_*` | 2 |
| 1080 | `admin.php:1080` | `callback~/^typeusermessage-(\w+)//` | savedata(Processing_value) | `admin_broadcast_*` | 2 |
| 1108 | `admin.php:1108` | `callback~/^typeagent-(\w+)//` | read marzban_panel; savedata(Processing_value); step->gettextSystemMessage | `admin_broadcast_*` | 2 |
| 1149 | `admin.php:1149` | `callback~/^locationmessage_(\w+)//` | savedata(Processing_value); step->gettextSystemMessage | `admin_broadcast_*` | 2 |
| 1175 | `admin.php:1175` | `callback~/^typepinmessage-(\w+)//` | savedata(Processing_value); step->gettextSystemMessage | `admin_broadcast_*` | 2 |
| 1212 | `admin.php:1212` | `callback~/^btntypemessage-(\w+)//` | savedata(Processing_value); step->gettextday; step->gettextSystemMessage | `admin_broadcast_*` | 2 |
| 1229 | `admin.php:1229` | `step:gettextday` | savedata(Processing_value); step->gettextSystemMessage | `admin_broadcast_*` | 2 |
| 1243 | `admin.php:1243` | `step:gettextSystemMessage` | savedata(Processing_value) | `admin_broadcast_*` | 2 |
| 1252 | `admin.php:1252` | `($userdata['typeservice'] == "xdaynotmessage")` | savedata(Processing_value) | `admin_broadcast_*` | 2 |
| 1259 | `admin.php:1259` | `($userdata['typeservice'] == "sendmessage")` | savedata(Processing_value); step->home | `admin_broadcast_*` | 2 |
| 1294 | `admin.php:1294` | `callback:startaction` | select user | `admin_broadcast_*` | 2 |
| 1322 | `admin.php:1322` | `($typeservice == "sendmessage")` | select user | `admin_broadcast_*` | 2 |
| 1326 | `admin.php:1326` | `($typeusermessage == "customer")` | select marzban_panel; read user; read invoice | `admin_broadcast_*` | 2 |
| 1340 | `admin.php:1340` | `($typeusermessage == "nonecustomer")` | select user; read user; read invoice | `admin_broadcast_*` | 2 |
| 1348 | `admin.php:1348` | `($typeusermessage == "customer")` | select marzban_panel; read user; read invoice | `admin_broadcast_*` | 2 |
| 1365 | `admin.php:1365` | `($typeusermessage == "nonecustomer")` | read user; read invoice | `admin_broadcast_*` | 2 |
| 1387 | `admin.php:1387` | `($typeservice == "forwardmessage")` | select user | `admin_broadcast_*` | 2 |
| 1391 | `admin.php:1391` | `($typeusermessage == "customer")` | select marzban_panel; read user; read invoice | `admin_broadcast_*` | 2 |
| 1405 | `admin.php:1405` | `($typeusermessage == "nonecustomer")` | select user; read user; read invoice | `admin_broadcast_*` | 2 |
| 1413 | `admin.php:1413` | `($typeusermessage == "customer")` | select marzban_panel; read user; read invoice | `admin_broadcast_*` | 2 |
| 1430 | `admin.php:1430` | `($typeusermessage == "nonecustomer")` | read user; read invoice | `admin_broadcast_*` | 2 |
| 1447 | `admin.php:1447` | `($typeservice == "xdaynotmessage")` | select marzban_panel; read invoice | `admin_broadcast_*` | 2 |
| 1468 | `admin.php:1468` | `($typeusermessage == "nonecustomer")` | read invoice; read user | `admin_broadcast_*` | 2 |
| 1490 | `admin.php:1490` | `callback:cancel_sendmessage` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_broadcast_*` | 2 |
| 1499 | `admin.php:1499` | `callback:smrules` | select message_rules; savedata(Processing_value) | `admin_broadcast_*` | 2 |
| 1535 | `admin.php:1535` | `callback:smnew` | savedata(Processing_value) | `admin_broadcast_*` | 2 |
| 1558 | `admin.php:1558` | `callback~/^smseg_(\w+)$//` | savedata(Processing_value); step->smparam; step->smtext | `admin_broadcast_*` | 2 |
| 1577 | `admin.php:1577` | `step:smparam` | savedata(Processing_value); step->smtext | `admin_broadcast_*` | 2 |
| 1589 | `admin.php:1589` | `step:smtext` | savedata(Processing_value) | `admin_broadcast_*` | 2 |
| 1624 | `admin.php:1624` | `callback~/^smbtn_(\w+)$//` | savedata(Processing_value) | `admin_broadcast_*` | 2 |
| 1642 | `admin.php:1642` | `callback~/^smfreq_(\w+)$//` | INSERT INTO message_rules; savedata(Processing_value); step->home | `admin_broadcast_*` | 2 |
| 1672 | `admin.php:1672` | `callback~/^smr_(\d+)$//` | select message_rules; read user | `admin_broadcast_*` | 2 |
| 1714 | `admin.php:1714` | `callback~/^smrun_(\d+)$//` | UPDATE message_rules SET; select message_rules; read message_rule_sent | `admin_broadcast_*` | 2 |
| 1757 | `admin.php:1757` | `callback:smcancel` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_broadcast_*` | 2 |
| 1764 | `admin.php:1764` | `callback~/^smtog_(\d+)$//` | UPDATE message_rules SET; select message_rules | `admin_broadcast_*` | 2 |
| 1779 | `admin.php:1779` | `callback~/^smdel_(\d+)$//` | select message_rules | `admin_broadcast_*` | 2 |
| 1795 | `admin.php:1795` | `callback~/^smdelyes_(\d+)$//` | DELETE FROM message_rules; DELETE FROM message_rule_sent; select message_rules; read message_rules; read message_rule_sent | `admin_broadcast_*` | 2 |
| 1814 | `admin.php:1814` | `callback~/sendmessageuser_(\w+)//` | savedata(Processing_value); step->sendmessagetext — direct single-user DM entry (M15); savedata iduser, step->sendmessagetext | `admin_user_send_message` | 1 |
| 1819 | `admin.php:1819` | `step:sendmessagetext` | savedata(Processing_value); step->sendmessagetid — DM text/photo capture into savedata text/type/photoid; step->sendmessagetid | `admin_user_send_message` | 1 |
| 1831 | `admin.php:1831` | `step:sendmessagetid` | step->home — DM send: sendmessage/sendphoto to savedata iduser, optional Responseuser reply button when allow-reply=1 | `admin_user_send_message` | 1 |
| 1871 | `admin.php:1871` | `text:keyboard.educationSection` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_articles_*` | 2 |
| 1873 | `admin.php:1873` | `text:keyboard.addEducation` | step->add_name_help | `admin_articles_*` | 2 |
| 1876 | `admin.php:1876` | `step:add_name_help` | update user.Processing_value; update help.category; INSERT INTO help; select help; step->add_dec; step->getcatgoryhelp | `admin_articles_*` | 2 |
| 1897 | `admin.php:1897` | `step:getcatgoryhelp` | update help.category; step->add_dec | `admin_articles_*` | 2 |
| 1901 | `admin.php:1901` | `step:add_dec` | update help.Media_os; update help.Description_os; update help.type_Media_os | `admin_articles_*` | 2 |
| 1908 | `admin.php:1908` | `($text)` | update help.Description_os | `admin_articles_*` | 2 |
| 1910 | `admin.php:1910` | `($video)` | update help.Media_os; update help.Description_os; update help.type_Media_os | `admin_articles_*` | 2 |
| 1916 | `admin.php:1916` | `($document)` | update help.Media_os; update help.Description_os; update help.type_Media_os; step->home | `admin_articles_*` | 2 |
| 1925 | `admin.php:1925` | `text:keyboard.deleteEducation` | step->remove_help | `admin_articles_*` | 2 |
| 1928 | `admin.php:1928` | `step:remove_help` | DELETE FROM help; read help; step->home | `admin_articles_*` | 2 |
| 1934 | `admin.php:1934` | `callback~/Response_(\w+)//` | update user.Processing_value; step->getmessageAsAdmin | `admin_support_replies` | 2 |
| 1939 | `admin.php:1939` | `step:getmessageAsAdmin` | step->home | `admin_support_replies` | 2 |
| 1963 | `admin.php:1963` | `text:keyboard.featureStatus` | update setting.Bot_Status | `admin_settings_*` | 2 |
| 1966 | `admin.php:1966` | `($setting['Bot_Status'] == $textbotlang['Admin']['Status']['botOff'])` | update setting.Bot_Status; update setting.roll_Status | `admin_settings_*` | 2 |
| 1971 | `admin.php:1971` | `($setting['roll_Status'] == $textbotlang['Admin']['Status']['rulesOff'])` | update setting.roll_Status; update setting.get_number | `admin_settings_*` | 2 |
| 1976 | `admin.php:1976` | `($setting['get_number'] == $textbotlang['Admin']['Status']['phoneVerifyOff'])` | update setting.get_number; update setting.iran_number | `admin_settings_*` | 2 |
| 1981 | `admin.php:1981` | `($setting['iran_number'] == $textbotlang['Admin']['Status']['iranPhoneOff'])` | update setting.iran_number | `admin_settings_*` | 2 |
| 1987 | `admin.php:1987` | `callback~/^featurecat-([a-z]+)$//` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_settings_*` | 2 |
| 1990 | `admin.php:1990` | `callback~/^feature-([a-z]+)-(\w+)$//` | update setting.cron_status | `admin_settings_*` | 2 |
| 2002 | `admin.php:2002` | `text:keyboard.botReports` | step->addchannelid | `admin_report_channel_set` | 2 |
| 2019 | `admin.php:2019` | `step:addchannelid` | update topicid.idreport; update setting.Channel_Report; step->home | `admin_report_channel_set` | 2 |
| 2035 | `admin.php:2035` | `text:keyboard.shopSettings` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_products_*` | 2 |
| 2037 | `admin.php:2037` | `text:keyboard.addProduct` | select marzban_panel; step->get_limit | `admin_products_*` | 2 |
| 2045 | `admin.php:2045` | `step:get_limit` | savedata(Processing_value); step->get_agent | `admin_products_*` | 2 |
| 2061 | `admin.php:2061` | `step:get_agent` | savedata(Processing_value); step->get_location | `admin_products_*` | 2 |
| 2070 | `admin.php:2070` | `step:get_location` | select marzban_panel; savedata(Processing_value); step->getcategory; step->gettimereset; step->get_time | `admin_products_*` | 2 |
| 2091 | `admin.php:2091` | `step:getcategory` | select category; select marzban_panel; savedata(Processing_value); step->gettimereset; step->get_time | `admin_products_*` | 2 |
| 2109 | `admin.php:2109` | `step:get_time` | savedata(Processing_value); step->get_price | `admin_products_*` | 2 |
| 2117 | `admin.php:2117` | `step:get_price` | savedata(Processing_value); step->gettimereset | `admin_products_*` | 2 |
| 2125 | `admin.php:2125` | `step:gettimereset` | select marzban_panel; savedata(Processing_value); step->getnote; step->endstep | `admin_products_*` | 2 |
| 2141 | `admin.php:2141` | `step:getnote` | savedata(Processing_value); step->endstep | `admin_products_*` | 2 |
| 2145 | `admin.php:2145` | `step:endstep` | INSERT INTO product; UPDATE product SET; step->home | `admin_products_*` | 2 |
| 2167 | `admin.php:2167` | `text:keyboard.adminSection` | select admin — admin list render: select admin fetchAll, removeadmin_/adminlist callbacks | `admin_accounts_*` | 2 |
| 2185 | `admin.php:2185` | `text:keyboard.setBotCommands` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head — setBotCommands: telegram setMyCommands (start/buy/services/free/wallet/help/support), no DB write | `admin_settings_*` | 2 |
| 2198 | `admin.php:2198` | `text:keyboard.generalSettings` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `OUT:bot-menu-navigation (admin sections menu)` | 2 |
| 2200 | `admin.php:2200` | `text:keyboard.supportSection` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `OUT:bot-menu-navigation (admin sections menu)` | 2 |
| 2202 | `admin.php:2202` | `callback~/^dup_override_credit_(\w+)$//` | update user.Processing_value; update user.Processing_value_one; select Payment_report; select user; admin_payment_is_main_bot(); step->home; step->addbalancemanual — dup_override_credit_ entry: main-bot + non-terminal guards, Processing_value[_one]=duplicate_credit_override:<id>, step->addbalancemanual | `admin_receipt_override` | 1 |
| 2244 | `admin.php:2244` | `callback~/^dup_override_credit_(\w+)$//` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head — non-administrator denial twin of dup_override_credit_ (miniapp equivalent: 403 not_admin) | `admin_receipt_override` | 1 |
| 2252 | `admin.php:2252` | `callback~/^dup_override_(\w+)$//` | update Payment_report.payment_Status; update user.Processing_value_one; update user.Processing_value_tow; update user.Processing_value_four; select Payment_report; select user; select PaySetting — dup_override_ DirectPayment delivery path (gate overrideAuthorized=true, claimPaymentPaid, receipt_record_override, DirectPayment(...,true)) | `admin_receipt_override` | 1 |
| 2420 | `admin.php:2420` | `callback~/Confirm_pay_(\w+)//` | update Payment_report.payment_Status; update user.Processing_value_one; update user.Processing_value_tow; update user.Processing_value_four; select Payment_report; select user; select PaySetting — ROOT Confirm_pay_ clone source (see Checklist R-receipts) | `admin_receipt_confirm` | 1 |
| 2586 | `admin.php:2586` | `callback~/reject_pay_(\w+)//` | update user.Processing_value; update user.Processing_value_one; update Payment_report.payment_Status; select Payment_report; admin_payment_is_main_bot() — reject_pay_ entry: payment_Status->reject immediate, step->reject-dec | `admin_receipt_reject` | 1 |
| 2623 | `admin.php:2623` | `step:reject-dec` | update Payment_report.dec_not_confirmed; select Payment_report; step->home — reject reason step: Payment_report.dec_not_confirmed=<admin text>, notify payer | `admin_receipt_reject` | 1 |
| 2639 | `admin.php:2639` | `text:keyboard.deleteProduct` | step->selectloc | `admin_products_*` | 2 |
| 2642 | `admin.php:2642` | `step:selectloc` | update user.Processing_value | `admin_products_*` | 2 |
| 2646 | `admin.php:2646` | `step:remove-product` | DELETE FROM product; read product; step->home | `admin_products_*` | 2 |
| 2657 | `admin.php:2657` | `text:keyboard.editProduct` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_products_*` | 2 |
| 2659 | `admin.php:2659` | `callback~/locationedit_(\w+)//` | update user.Processing_value_one | `admin_products_*` | 2 |
| 2678 | `admin.php:2678` | `callback~/^typeagenteditproduct_(\w+)//` | update user.Processing_value_tow; select marzban_panel; read product | `admin_products_*` | 2 |
| 2703 | `admin.php:2703` | `callback~/^productedit_(\w+)//` | update user.Processing_value; select marzban_panel; select invoice; read product; step->home | `admin_products_*` | 2 |
| 2718 | `admin.php:2718` | `text:keyboard.price` | step->change_price | `admin_products_*` | 2 |
| 2721 | `admin.php:2721` | `step:change_price` | UPDATE product SET; select marzban_panel; step->home | `admin_products_*` | 2 |
| 2735 | `admin.php:2735` | `text:keyboard.note` | step->change_note | `admin_products_*` | 2 |
| 2738 | `admin.php:2738` | `step:change_note` | UPDATE product SET; select marzban_panel; step->home | `admin_products_*` | 2 |
| 2748 | `admin.php:2748` | `text:keyboard.category` | step->change_categroy | `admin_products_*` | 2 |
| 2751 | `admin.php:2751` | `step:change_categroy` | UPDATE product SET; select category; select marzban_panel; step->home | `admin_products_*` | 2 |
| 2766 | `admin.php:2766` | `text:keyboard.productName` | step->change_name | `admin_products_*` | 2 |
| 2769 | `admin.php:2769` | `step:change_name` | UPDATE product SET; select marzban_panel; step->home | `admin_products_*` | 2 |
| 2791 | `admin.php:2791` | `text:keyboard.userType` | step->change_type_agent | `admin_products_*` | 2 |
| 2794 | `admin.php:2794` | `step:change_type_agent` | update user.Processing_value_tow; UPDATE product SET; select marzban_panel; step->home | `admin_products_*` | 2 |
| 2809 | `admin.php:2809` | `text:keyboard.volumeResetType` | step->change_reset_data | `admin_products_*` | 2 |
| 2812 | `admin.php:2812` | `step:change_reset_data` | UPDATE product SET; select marzban_panel; step->home | `admin_products_*` | 2 |
| 2822 | `admin.php:2822` | `text:keyboard.productLocation` | step->change_loc_data | `admin_products_*` | 2 |
| 2825 | `admin.php:2825` | `step:change_loc_data` | update user.Processing_value_one; UPDATE product SET; UPDATE invoice SET; select product; select marzban_panel; step->home | `admin_products_*` | 2 |
| 2851 | `admin.php:2851` | `text:keyboard.volume` | step->change_val | `admin_products_*` | 2 |
| 2854 | `admin.php:2854` | `step:change_val` | UPDATE product SET; select product; select marzban_panel; step->home | `admin_products_*` | 2 |
| 2869 | `admin.php:2869` | `text:keyboard.time` | step->change_time | `admin_products_*` | 2 |
| 2872 | `admin.php:2872` | `step:change_time` | UPDATE product SET; select marzban_panel; step->home | `admin_products_*` | 2 |
| 2886 | `admin.php:2886` | `callback:balanceaddall` | step->add_Balance_all | `admin_users_mass_balance` | 2 |
| 2889 | `admin.php:2889` | `step:add_Balance_all` | savedata(Processing_value); step->home | `admin_users_mass_balance` | 2 |
| 2912 | `admin.php:2912` | `callback~/typebalanceall_(\w+)//` | savedata(Processing_value) | `admin_users_mass_balance` | 2 |
| 2939 | `admin.php:2939` | `callback~/typecustomer_(\w+)//` | savedata(Processing_value); step->getmeesagestatus | `admin_users_mass_balance` | 2 |
| 2944 | `admin.php:2944` | `step:getmeesagestatus` | read invoice | `admin_users_mass_balance` | 2 |
| 2950 | `admin.php:2950` | `($userdata['typecustomer'] == "notcustomer")` | read invoice | `admin_users_mass_balance` | 2 |
| 2959 | `admin.php:2959` | `($userdata['typecustomer'] == "notcustomer")` | read invoice; read user; step->home | `admin_users_mass_balance` | 2 |
| 2993 | `admin.php:2993` | `callback:searchuser` | step->show_info — searchuser entry: step->show_info | `admin_users_list` | 1 |
| 2996 | `admin.php:2996` | `step:show_info` | bot flow control only (see block) — show_info/manageuser_/updateinfouser_//user //id lookup by user.id (aggregates invoice/Payment_report; menu of user ops) | `admin_user_detail` | 1 |
| 2999 | `admin.php:2999` | `(explode(" ", $text)[0] == "/user")` | bot flow control only (see block) — '/user ' text lookup twin (same block as 2996 in source order) | `admin_user_detail` | 1 |
| 3001 | `admin.php:3001` | `(explode(" ", $text)[0] == "/id")` | select invoice; select user; read invoice; read Payment_report; step->home — '/id ' text lookup twin (same block) | `admin_user_detail` | 1 |
| 3165 | `admin.php:3165` | `callback:giftcode_create` | savedata(Processing_value); step->get_code | `admin_giftcodes_*` | 2 |
| 3169 | `admin.php:3169` | `step:get_code` | savedata(Processing_value); step->get_price_code | `admin_giftcodes_*` | 2 |
| 3177 | `admin.php:3177` | `step:get_price_code` | savedata(Processing_value); step->getlimitcodedis | `admin_giftcodes_*` | 2 |
| 3185 | `admin.php:3185` | `step:getlimitcodedis` | INSERT INTO Discount; step->home | `admin_giftcodes_*` | 2 |
| 3192 | `admin.php:3192` | `text:keyboard.manageGiftCode` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_giftcodes_*` | 2 |
| 3195 | `admin.php:3195` | `callback:giftcode_list` | DELETE FROM Discount; read Discount; step->home | `admin_giftcodes_*` | 2 |
| 3203 | `admin.php:3203` | `callback~/^giftcode_show_(\w+)$//` | select Discount | `admin_giftcodes_*` | 2 |
| 3218 | `admin.php:3218` | `callback:shopmenu_open` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_settings_*` | 2 |
| 3221 | `admin.php:3221` | `text:keyboard.usernameMethod` | step->updatemethodusername | `admin_settings_*` | 2 |
| 3225 | `admin.php:3225` | `step:updatemethodusername` | update marzban_panel.MethodUsername; select marzban_panel; step->getnamecustom; step->home | `admin_settings_*` | 2 |
| 3245 | `admin.php:3245` | `step:getnamecustom` | update marzban_panel.namecustom; select marzban_panel; step->home | `admin_settings_*` | 2 |
| 3254 | `admin.php:3254` | `text:keyboard.backToCardSettings` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_gateway_settings_set` | 3 |
| 3256 | `admin.php:3256` | `text:keyboard.setCardNumber` | step->changecard | `admin_gateway_settings_set` | 3 |
| 3260 | `admin.php:3260` | `step:changecard` | update user.Processing_value; step->getnamecard | `admin_gateway_settings_set` | 3 |
| 3272 | `admin.php:3272` | `step:getnamecard` | INSERT INTO card_number; step->home | `admin_gateway_settings_set` | 3 |
| 3290 | `admin.php:3290` | `text:🧩 api plisio` | select PaySetting; step->apinowpayment **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3295 | `admin.php:3295` | `step:apinowpayment` | update PaySetting.ValuePay; step->home **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3299 | `admin.php:3299` | `text:keyboard.apiNowPayment` | select PaySetting; step->marchent_tronseller **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3304 | `admin.php:3304` | `step:marchent_tronseller` | update PaySetting.ValuePay; step->home **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3308 | `admin.php:3308` | `text:keyboard.setAqayePardakhtMerchant` | select PaySetting; step->merchant_id_aqayepardakht **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3313 | `admin.php:3313` | `step:merchant_id_aqayepardakht` | update PaySetting.ValuePay; step->home **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3317 | `admin.php:3317` | `text:keyboard.zarinPalMerchant` | select PaySetting; step->merchant_zarinpal **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3322 | `admin.php:3322` | `step:merchant_zarinpal` | update PaySetting.ValuePay; step->home **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3326 | `admin.php:3326` | `text:keyboard.varizaApiToken` | select PaySetting; step->variza_api_token **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3331 | `admin.php:3331` | `step:variza_api_token` | update PaySetting.ValuePay; step->home **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3335 | `admin.php:3335` | `text:keyboard.varizaWebhookSecret` | select PaySetting; step->variza_webhook_secret **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3340 | `admin.php:3340` | `step:variza_webhook_secret` | update PaySetting.ValuePay; step->home **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 3344 | `admin.php:3344` | `text:Admin.btnKeyboard` | step->GetLocationEdit | `admin_panel_health` | 2 |
| 3347 | `admin.php:3347` | `step:GetLocationEdit` | select marzban_panel; read invoice | `admin_panel_health` | 2 |
| 3384 | `admin.php:3384` | `(isset($Check_token['detail']) && $Check_token['detail'] == "Incorrect username or password")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3391 | `admin.php:3391` | `($marzban_list_get['type'] == "x-ui_single")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3395 | `admin.php:3395` | `(isset($status_server['error']) && $status_server['error'] != 200)` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3438 | `admin.php:3438` | `($marzban_list_get['type'] == "mirza_agent")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3440 | `admin.php:3440` | `($marzban_list_get['type'] == "hiddify")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3445 | `admin.php:3445` | `(!empty($System_Stats['error']))` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3456 | `admin.php:3456` | `(isset($System_Stats['message']) && $System_Stats['message'] == "Unathorized")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3463 | `admin.php:3463` | `($marzban_list_get['type'] == "Manualsale")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3465 | `admin.php:3465` | `($marzban_list_get['type'] == "marzneshin")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3473 | `admin.php:3473` | `(!empty($System_Stats['error']))` | read invoice | `admin_panel_health` | 2 |
| 3493 | `admin.php:3493` | `(isset($Check_token['detail']) && $Check_token['detail'] == "Incorrect username or password")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3500 | `admin.php:3500` | `($marzban_list_get['type'] == "WGDashboard")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panel_health` | 2 |
| 3502 | `admin.php:3502` | `($marzban_list_get['type'] == "ibsng")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head **[CREDENTIAL §B.3 write-only]** | `admin_panel_health` | 2 |
| 3509 | `admin.php:3509` | `($marzban_list_get['type'] == "mikrotik")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head **[CREDENTIAL §B.3 write-only]** | `admin_panel_health` | 2 |
| 3520 | `admin.php:3520` | `(in_array($marzban_list_get['type'], ["rebecca", "nexora", "wg_mate"]))` | read invoice | `admin_panel_health` | 2 |
| 3535 | `admin.php:3535` | `(!empty($Check_connection['status']) && $Check_connection['status'] == 401)` | update user.Processing_value; step->home | `admin_panel_health` | 2 |
| 3547 | `admin.php:3547` | `text:keyboard.panelName` | step->GetNameNew | `admin_panels_*` | 2 |
| 3550 | `admin.php:3550` | `step:GetNameNew` | update marzban_panel.name_panel; update invoice.Service_location; update product.Location; update user.Processing_value; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 3566 | `admin.php:3566` | `text:keyboard.editPanelUrl` | step->GeturlNew | `admin_panels_*` | 2 |
| 3569 | `admin.php:3569` | `step:GeturlNew` | update marzban_panel.url_panel; update marzban_panel.datelogin; select marzban_panel; step->home **[CREDENTIAL §B.3 write-only]** — credential fields in block → Phase 3 (§B.3) | `admin_panels_*` | 3 |
| 3580 | `admin.php:3580` | `text:keyboard.changeUserGroup` | step->getagentpanel | `admin_panels_*` | 2 |
| 3583 | `admin.php:3583` | `step:getagentpanel` | update marzban_panel.agent; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 3588 | `admin.php:3588` | `text:Admin.managepanel` | step->GeturlNewx | `admin_panels_*` | 2 |
| 3591 | `admin.php:3591` | `step:GeturlNewx` | update marzban_panel.linksubx; select marzban_panel; step->home | `admin_panels_*` | 3 |
| 3621 | `admin.php:3621` | `text:🔗 uuid admin` | step->getuuidadmin | `admin_panels_*` | 2 |
| 3624 | `admin.php:3624` | `step:getuuidadmin` | update marzban_panel.secret_code; select marzban_panel; step->home **[CREDENTIAL §B.3 write-only]** — credential write → Phase 3 (§B.3) | `admin_panels_*` | 3 |
| 3629 | `admin.php:3629` | `text:keyboard.accountCreateLimit` | step->getlimitnew | `admin_panels_*` | 2 |
| 3632 | `admin.php:3632` | `step:getlimitnew` | update marzban_panel.limit_panel; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 3637 | `admin.php:3637` | `text:keyboard.testServiceTime` | step->updatetime | `admin_panels_*` | 2 |
| 3640 | `admin.php:3640` | `step:updatetime` | update marzban_panel.time_usertest; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 3649 | `admin.php:3649` | `text:keyboard.testAccountVolume` | step->val_usertest | `admin_panels_*` | 2 |
| 3652 | `admin.php:3652` | `step:val_usertest` | update marzban_panel.val_usertest; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 3661 | `admin.php:3661` | `text:keyboard.setInboundId` | step->getinboundiid | `admin_panels_*` | 2 |
| 3664 | `admin.php:3664` | `step:getinboundiid` | update marzban_panel.inboundid; step->home | `admin_panels_*` | 2 |
| 3668 | `admin.php:3668` | `text:keyboard.editUsername` | step->GetusernameNew | `admin_panels_*` | 2 |
| 3671 | `admin.php:3671` | `step:GetusernameNew` | update marzban_panel.username_panel; update marzban_panel.datelogin; select marzban_panel; step->home | `admin_panels_*` | 3 |
| 3677 | `admin.php:3677` | `text:keyboard.editPassword` | step->GetpaawordNew | `admin_panels_*` | 2 |
| 3680 | `admin.php:3680` | `step:GetpaawordNew` | update marzban_panel.password_panel; update marzban_panel.datelogin; select marzban_panel; step->home **[CREDENTIAL §B.3 write-only]** — credential fields in block → Phase 3 (§B.3) | `admin_panels_*` | 3 |
| 3686 | `admin.php:3686` | `text:keyboard.deletePanel` | step->confirmremovepanel | `admin_panels_*` | 2 |
| 3689 | `admin.php:3689` | `step:confirmremovepanel` | DELETE FROM marzban_panel; UPDATE product SET; select marzban_panel; read invoice; read marzban_panel; step->home | `admin_panels_*` | 2 |
| 3755 | `admin.php:3755` | `callback:backlistuser` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_users_list` | 1 |
| 3799 | `admin.php:3799` | `callback:alllistusers` | update user.pagenumber; read user | `admin_users_list` | 1 |
| 3852 | `admin.php:3852` | `callback:next_pageuser` | update user.pagenumber; select user; read user | `admin_users_list` | 1 |
| 3905 | `admin.php:3905` | `callback:previous_pageuser` | update user.pagenumber; read user | `admin_users_list` | 1 |
| 3956 | `admin.php:3956` | `callback:agentlistusers` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_users_list` | 1 |
| 3969 | `admin.php:3969` | `callback~/agenttypshowlist_(\w+)//` | update user.pagenumber; read user | `admin_users_list` | 1 |
| 4027 | `admin.php:4027` | `callback~/next_pageuseragent_(\w+)//` | update user.pagenumber; select user; read user | `admin_users_list` | 1 |
| 4089 | `admin.php:4089` | `callback~/previous_pageuseragent_(\w+)//` | update user.pagenumber; read user | `admin_users_list` | 1 |
| 4149 | `admin.php:4149` | `callback:balanceuserlist` | update user.pagenumber; read user | `admin_users_list` | 1 |
| 4202 | `admin.php:4202` | `callback:next_pageuserbalance` | update user.pagenumber; select user; read user | `admin_users_list` | 1 |
| 4255 | `admin.php:4255` | `callback:previous_pageuserbalance` | update user.pagenumber; read user | `admin_users_list` | 1 |
| 4306 | `admin.php:4306` | `callback:listrefral` | update user.pagenumber; read user | `admin_users_list` | 1 |
| 4359 | `admin.php:4359` | `callback:next_pageuserrefral` | update user.pagenumber; select user; read user | `admin_users_list` | 1 |
| 4412 | `admin.php:4412` | `callback:previous_pageuserrefral` | update user.pagenumber; read user | `admin_users_list` | 1 |
| 4463 | `admin.php:4463` | `callback~/addbalanceuser_(\w+)//` | update user.Processing_value; select user; step->home; step->addbalanceusercurrent — addbalanceuser_ entry (direction=add) | `admin_user_balance_adjust` | 1 |
| 4480 | `admin.php:4480` | `step:addbalanceusercurrent` | update user.Processing_value; select user; normalize_amount_input(); step->home; step->manual_balance_reason — add amount step: normalize_amount_input, cap 100000000, context manual_action=add | `admin_user_balance_adjust` | 1 |
| 4505 | `admin.php:4505` | `callback~/lowbalanceuser_(\w+)//` | update user.Processing_value; select user; step->home; step->addbalanceuser — lowbalanceuser_ entry (direction=deduct) | `admin_user_balance_adjust` | 1 |
| 4522 | `admin.php:4522` | `step:addbalanceuser` | update user.Processing_value; select user; normalize_amount_input(); step->home; step->manual_balance_reason — deduct amount step: context manual_action=deduct | `admin_user_balance_adjust` | 1 |
| 4547 | `admin.php:4547` | `callback~/banuserlist_(\w+)//` | select user — banuserlist_/blockuserfake_ confirm prompt; already-block guard User_Status=block | `admin_user_block` | 1 |
| 4562 | `admin.php:4562` | `step:adddecriptionblock` | update user.description_blocking; step->home — block description step: user.description_blocking=<text> for Processing_value target | `admin_user_block` | 1 |
| 4567 | `admin.php:4567` | `callback~/acceptblock_(\w+)//` | update user.Processing_value; update user.User_Status; step->adddecriptionblock — acceptblock_: user.User_Status=block, step->adddecriptionblock, report-channel notify | `admin_user_block` | 1 |
| 4591 | `admin.php:4591` | `callback~/verify_(\w+)//` | update user.verify — verify_: user.verify='1' | `admin_user_verify` | 1 |
| 4596 | `admin.php:4596` | `callback~/unverify-(\w+)//` | update user.verify — unverify-: user.verify='0' | `admin_user_verify` | 1 |
| 4602 | `admin.php:4602` | `callback~/unbanuserr_(\w+)//` | update user.User_Status; update user.description_blocking; select user; step->home — unbanuserr_: user.User_Status='Active', description_blocking=' ', notify user+report | `admin_user_block` | 1 |
| 4631 | `admin.php:4631` | `callback~/confirmnumber_(\w+)//` | update user.number — confirmnumber_: user.number='confrim number by admin' (verbatim sentinel, sic) | `admin_user_confirm_phone` | 1 |
| 4635 | `admin.php:4635` | `callback~/viewpaymentuser_(\w+)//` | read Payment_report; admin_deposit_override_recoverable(); admin_payment_refundable() — viewpaymentuser_: Payment_report WHERE id_user AND main-bot, review keyboard (override/refund-held) | `admin_user_payments` | 1 |
| 4658 | `admin.php:4658` | `callback~/balancelog_(\w+)//` | select user; read BalanceLog; step->home — balancelog_: BalanceLog last 10 rows ORDER BY id DESC | `admin_user_balance_log` | 1 |
| 4711 | `admin.php:4711` | `callback~/affiliates-(\w+)//` | select user — affiliates- list: user WHERE affiliates=<id> (read side of affiliates_remove) | `admin_user_detail` | 1 |
| 4731 | `admin.php:4731` | `callback~/removeaffiliate-(\w+)//` | update user.affiliatescount; update user.affiliates; select user — removeaffiliate-<target>: parent affiliatescount-1, target affiliates='0' (see Checklist §I.5) | `OUT:deferred (single-detach affiliates; no frozen Phase 1 payload — Phase 2 deferred, §I.5)` | 2 |
| 4739 | `admin.php:4739` | `callback~/removeaffiliateuser-(\w+)//` | update user.affiliatescount; update user.affiliates — removeaffiliateuser-<id>: user.affiliatescount='0' for id + affiliates='0' for all rows with affiliates=id (see Checklist) | `admin_user_affiliates_remove` | 1 |
| 4744 | `admin.php:4744` | `callback~/removeservice-(.*)//` | select invoice; ManagePanel->DataUser; ManagePanel->RemoveUser; RemoveUser(); DataUser(); step->home — removeservice-<id_invoice>: DataUser read (ignored), RemoveUser unconditional, invoice.Status=removebyadmin unconditional | `admin_service_remove` | 1 |
| 4753 | `admin.php:4753` | `callback~/removeserviceandback-(\w+)//` | UPDATE invoice SET; select invoice; read user; ManagePanel->DataUser; ManagePanel->RemoveUser; addBalance(); log_balance_change() — removeserviceandback- clone source (see Checklist remove-family) | `admin_service_remove_refund` | 1 |
| 4840 | `admin.php:4840` | `callback:discountcode_create` | savedata(Processing_value); step->get_codesell | `admin_discounts_*` | 2 |
| 4844 | `admin.php:4844` | `step:get_codesell` | select DiscountSell; select Discount; savedata(Processing_value); step->get_price_codesell | `admin_discounts_*` | 2 |
| 4853 | `admin.php:4853` | `step:get_codesell` | select DiscountSell; select Discount; savedata(Processing_value); step->get_price_codesell | `admin_discounts_*` | 2 |
| 4867 | `admin.php:4867` | `step:get_price_codesell` | savedata(Processing_value); step->getlimitcode | `admin_discounts_*` | 2 |
| 4875 | `admin.php:4875` | `step:getlimitcode` | savedata(Processing_value); step->gettypecodeagent | `admin_discounts_*` | 2 |
| 4892 | `admin.php:4892` | `step:gettypecodeagent` | savedata(Processing_value); step->gettimediscount | `admin_discounts_*` | 2 |
| 4896 | `admin.php:4896` | `step:gettimediscount` | savedata(Processing_value); step->getfirstdiscount | `admin_discounts_*` | 2 |
| 4913 | `admin.php:4913` | `step:gettimediscount` | savedata(Processing_value); step->getfirstdiscount | `admin_discounts_*` | 2 |
| 4927 | `admin.php:4927` | `callback~/discountlimitbuy_(\w+)//` | savedata(Processing_value); step->getuseuser | `admin_discounts_*` | 2 |
| 4949 | `admin.php:4949` | `callback~/discounttype_(\w+)//` | savedata(Processing_value); step->getuseuser | `admin_discounts_*` | 2 |
| 4953 | `admin.php:4953` | `step:getuseuser` | savedata(Processing_value); step->getlocdiscount | `admin_discounts_*` | 2 |
| 4962 | `admin.php:4962` | `step:getlocdiscount` | select marzban_panel; savedata(Processing_value); step->getproductdiscount | `admin_discounts_*` | 2 |
| 4972 | `admin.php:4972` | `step:getproductdiscount` | INSERT INTO DiscountSell; select product; select DiscountSell; select Discount; step->home | `admin_discounts_*` | 2 |
| 5006 | `admin.php:5006` | `text:keyboard.manageDiscountCode` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_discounts_*` | 2 |
| 5009 | `admin.php:5009` | `callback:discountcode_list` | DELETE FROM Giftcodeconsumed; DELETE FROM DiscountSell; read Giftcodeconsumed; read DiscountSell; step->home | `admin_discounts_*` | 2 |
| 5019 | `admin.php:5019` | `callback~/^discountcode_show_(\w+)$//` | select DiscountSell; select marzban_panel; select product | `admin_discounts_*` | 2 |
| 5064 | `admin.php:5064` | `text:/end` | update user.Processing_value; select marzban_panel; step->home — '/end' inbound-wizard terminator: marzneshin vs marzban panelOptions, step->home | `admin_panels_*` | 2 |
| 5076 | `admin.php:5076` | `text:keyboard.supportId` | select PaySetting; step->CartDirect | `admin_card_settings_*` | 2 |
| 5081 | `admin.php:5081` | `step:CartDirect` | update PaySetting.ValuePay; step->home | `admin_card_settings_*` | 2 |
| 5085 | `admin.php:5085` | `text:keyboard.offlineGatewayPv` | select PaySetting | `admin_card_settings_*` | 2 |
| 5095 | `admin.php:5095` | `callback:oncardpv` | update PaySetting.ValuePay | `admin_card_settings_*` | 2 |
| 5098 | `admin.php:5098` | `callback:offcardpv` | update PaySetting.ValuePay | `admin_card_settings_*` | 2 |
| 5101 | `admin.php:5101` | `callback~/addbalamceuser_(\w+)//` | update user.Processing_value; select Payment_report; select user; admin_payment_is_main_bot(); receipt_paid_gate(); receipt_send_prior_preview(); receipt_render_duplicate_warning() — addbalamceuser_<id_order> entry: main-bot + not paid/reject guards, duplicate gate preview, step->addbalancemanual | `admin_balance_manual_credit` | 1 |
| 5171 | `admin.php:5171` | `step:addbalancemanual` | update user.Processing_value; update user.Processing_value_one; select Payment_report; select user; admin_payment_is_main_bot(); normalize_amount_input(); step->home — addbalancemanual amount step; context manual_action=payment + manual_duplicate_override flag | `admin_balance_manual_credit` | 1 |
| 5206 | `admin.php:5206` | `step:manual_balance_reason` | select user; select Payment_report; admin_manual_balance_add(); admin_manual_balance_deduct(); admin_manual_payment_credit(); admin_payment_is_main_bot(); receipt_paid_gate() — manual_balance_reason dispatcher: add->admin_manual_balance_add, deduct->admin_manual_balance_deduct, payment->admin_manual_payment_credit under receipt_lock_acquire (see Checklist) | `admin_balance_manual_credit` | 1 |
| 5342 | `admin.php:5342` | `(($result['code'] ?? '') === 'already')` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head — inner result branch: manual credit code=already (reviewedPayment) | `admin_balance_manual_credit` | 1 |
| 5344 | `admin.php:5344` | `(($result['code'] ?? '') === 'overflow')` | step->home — inner result branch: manual credit code=overflow | `admin_balance_manual_credit` | 1 |
| 5367 | `admin.php:5367` | `callback~/refund_held_order_(\w+)//` | UPDATE Payment_report SET; select Payment_report; read user; admin_payment_refundable(); addBalance(); log_balance_change(); paymentOrder() — refund_held_order_: claim reconciled held_limit->refunded, addBalance price, log source=refund (proposed endpoint, not in frozen table — Task 14 must add) | `admin_receipt_refund_held` | 1 |
| 5464 | `admin.php:5464` | `callback~/override_deposit_(\w+)//` | update user.Processing_value; select Payment_report; select user; admin_deposit_override_recoverable(); paymentOrder(); normalize_non_negative_amount(); step->home — override_deposit_ entry: admin_deposit_override_recoverable + topup-purpose gate, step->override_deposit_reason | `admin_receipt_override` | 1 |
| 5517 | `admin.php:5517` | `step:override_deposit_reason` | UPDATE BalanceLog SET; select Payment_report; select user; read BalanceLog; admin_deposit_override_recoverable(); log_balance_change(); credit_topup() — override_deposit_reason: credit_topup(id,true), BalanceLog source->manual_override with actor+reason | `admin_receipt_override` | 1 |
| 5571 | `admin.php:5571` | `(($overrideResult['code'] ?? '') === 'already')` | step->home — inner result branch: credit_topup code=already | `admin_receipt_override` | 1 |
| 5578 | `admin.php:5578` | `callback:dailydepositlimitaccount` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_deposit_settings_*` | 2 |
| 5580 | `admin.php:5580` | `callback:maxwalletbalanceaccount` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_deposit_settings_*` | 2 |
| 5582 | `admin.php:5582` | `callback~/^depositrole_(dailydepositlimit\|maxwalletbalance\|minbalancecart)_(f\|n\|n2\|allusers)$//` | update user.Processing_value | `admin_deposit_settings_*` | 2 |
| 5588 | `admin.php:5588` | `($settingName === 'maxwalletbalance')` | step->deposit_limit_amount | `admin_deposit_settings_*` | 2 |
| 5595 | `admin.php:5595` | `step:deposit_limit_amount` | normalize_non_negative_amount(); step->home | `admin_deposit_settings_*` | 2 |
| 5616 | `admin.php:5616` | `callback:autoconfirmmaxaccount` | step->autoconfirmmax_amount | `admin_deposit_settings_*` | 2 |
| 5619 | `admin.php:5619` | `step:autoconfirmmax_amount` | update PaySetting.ValuePay; normalize_non_negative_amount(); step->home | `admin_deposit_settings_*` | 2 |
| 5628 | `admin.php:5628` | `callback:mainbalanceaccount` | step->minbalance | `admin_deposit_settings_*` | 2 |
| 5632 | `admin.php:5632` | `step:minbalance` | update user.Processing_value; normalize_non_negative_amount(); step->getagentbalancemin | `admin_deposit_settings_*` | 2 |
| 5641 | `admin.php:5641` | `step:getagentbalancemin` | normalize_non_negative_amount(); step->home | `admin_deposit_settings_*` | 2 |
| 5656 | `admin.php:5656` | `callback:maxbalanceaccount` | step->maxbalance | `admin_deposit_settings_*` | 2 |
| 5660 | `admin.php:5660` | `step:maxbalance` | update user.Processing_value; normalize_non_negative_amount(); step->getagentbalancemax | `admin_deposit_settings_*` | 2 |
| 5669 | `admin.php:5669` | `step:getagentbalancemax` | normalize_non_negative_amount(); step->home | `admin_deposit_settings_*` | 2 |
| 5684 | `admin.php:5684` | `callback~/removeagent_(\w+)//` | update user.agent; update user.pricediscount; update user.maxbuyagent; update user.expire; DELETE FROM Requestagent; read Requestagent; step->home | `admin_agents_*` | 2 |
| 5699 | `admin.php:5699` | `callback~/addagent_(\w+)//` | update user.Processing_value; step->gettypeagentoflist | `admin_agents_*` | 2 |
| 5710 | `admin.php:5710` | `step:gettypeagentoflist` | update user.expire; update user.agent; step->home | `admin_agents_*` | 2 |
| 5720 | `admin.php:5720` | `callback~/Percentlow_(\w+)//` | update user.Processing_value; step->getpercentuser | `admin_agents_*` | 2 |
| 5731 | `admin.php:5731` | `step:getpercentuser` | update user.pricediscount; step->home | `admin_agents_*` | 2 |
| 5739 | `admin.php:5739` | `callback~/maxbuyagent_(\w+)//` | update user.Processing_value; step->getmaxbuyagent | `admin_agents_*` | 2 |
| 5744 | `admin.php:5744` | `step:getmaxbuyagent` | update user.maxbuyagent; step->home | `admin_agents_*` | 2 |
| 5752 | `admin.php:5752` | `callback~/agentsale_(\w+)//` | update user.Processing_value; step->home | `admin_agents_*` | 2 |
| 5763 | `admin.php:5763` | `callback~/setminsale_(\w+)//` | update user.Processing_value; step->home; step->getminsaleagent | `admin_agents_*` | 2 |
| 5774 | `admin.php:5774` | `step:getminsaleagent` | update user.minsaleagent; normalize_non_negative_amount(); step->home | `admin_agents_*` | 2 |
| 5793 | `admin.php:5793` | `callback~/setmaxsale_(\w+)//` | update user.Processing_value; step->home; step->getmaxsaleagent | `admin_agents_*` | 2 |
| 5804 | `admin.php:5804` | `step:getmaxsaleagent` | update user.maxsaleagent; normalize_non_negative_amount(); step->home | `admin_agents_*` | 2 |
| 5823 | `admin.php:5823` | `callback~/saleperiod_set_(none\|daily\|monthly)_(\w+)//` | update user.saleperiodagent; step->home | `admin_agents_*` | 2 |
| 5854 | `admin.php:5854` | `callback~/saleperiod_(\w+)//` | update user.Processing_value; step->home | `admin_agents_*` | 2 |
| 5865 | `admin.php:5865` | `callback~/setsalecap_(\w+)//` | update user.Processing_value; step->home; step->getsalecapagent | `admin_agents_*` | 2 |
| 5876 | `admin.php:5876` | `step:getsalecapagent` | update user.salecapagent; normalize_non_negative_amount(); step->home | `admin_agents_*` | 2 |
| 5898 | `admin.php:5898` | `callback~/agentsalestats_(\w+)//` | update user.Processing_value; step->home | `admin_agents_*` | 2 |
| 5909 | `admin.php:5909` | `callback:searchorder` | step->GetusernameconfigAndOrdedrs | `admin_services_list` | 1 |
| 5912 | `admin.php:5912` | `step:GetusernameconfigAndOrdedrs` | read invoice — GetusernameconfigAndOrdedrs//config /manageinvoice_ detail: invoice by username/note LIKE or id_invoice, panel DataUser inspection (status/expire/traffic/sub_updated_at), service_other history (extend_user_by_admin etc) | `admin_service_detail` | 1 |
| 5919 | `admin.php:5919` | `(isset($text[0]) && $text[0] == "/")` | select invoice; select product; read invoice; read service_other; ManagePanel->DataUser; DataUser(); step->home — inner '/'-text twin of 5912 detail lookup | `admin_service_detail` | 1 |
| 6025 | `admin.php:6025` | `($DataUserOut['online_at'] == "offline")` | read service_other; step->home — inner branch: DataUser online_at=offline label in detail view | `admin_service_detail` | 1 |
| 6118 | `admin.php:6118` | `text:keyboard.shopFeatureStatus` | select shopSetting | `admin_settings_*` | 2 |
| 6229 | `admin.php:6229` | `callback~/^editshops-(.*)-(.*)//` | bot flow control only (see block) | `admin_settings_*` | 2 |
| 6238 | `admin.php:6238` | `($type == "discountentry")` | bot flow control only (see block) | `admin_settings_*` | 2 |
| 6241 | `admin.php:6241` | `($type == "extravolunme")` | update shopSetting.value | `admin_settings_*` | 2 |
| 6248 | `admin.php:6248` | `($type == "paydirect")` | update shopSetting.value | `admin_settings_*` | 2 |
| 6255 | `admin.php:6255` | `($type == "statustimeextra")` | update shopSetting.value | `admin_settings_*` | 2 |
| 6262 | `admin.php:6262` | `($type == "disorderss")` | update shopSetting.value | `admin_settings_*` | 2 |
| 6269 | `admin.php:6269` | `($type == "categroygenral")` | update setting.statuscategorygenral | `admin_settings_*` | 2 |
| 6276 | `admin.php:6276` | `($type == "changgestatus")` | update shopSetting.value | `admin_settings_*` | 2 |
| 6283 | `admin.php:6283` | `($type == "showprice")` | update shopSetting.value | `admin_settings_*` | 2 |
| 6290 | `admin.php:6290` | `($type == "showconfig")` | update shopSetting.value | `admin_settings_*` | 2 |
| 6297 | `admin.php:6297` | `($type == "removeservicebackbtn")` | update shopSetting.value | `admin_settings_*` | 2 |
| 6304 | `admin.php:6304` | `($type == "categorytime")` | update setting.statuscategory; select setting; select shopSetting | `admin_settings_*` | 2 |
| 6423 | `admin.php:6423` | `callback:globalsalepercent` | step->get_globalsale_percent | `admin_settings_*` | 2 |
| 6426 | `admin.php:6426` | `step:get_globalsale_percent` | step->home | `admin_settings_*` | 2 |
| 6435 | `admin.php:6435` | `callback~/rejectremoceserviceadmin-(\w+)//` | update user.Processing_value; select invoice; select cancel_service; step->descriptionsrequsts — rejectremoceserviceadmin-<id_invoice>: cancel_service guard, step->descriptionsrequsts | `admin_remove_request_decide` | 1 |
| 6451 | `admin.php:6451` | `step:descriptionsrequsts` | update cancel_service.status; update cancel_service.description; select invoice; step->home — reject reason step: cancel_service.status=reject + description=<text> by username, notify owner | `admin_remove_request_decide` | 1 |
| 6458 | `admin.php:6458` | `callback~/remoceserviceadmin-(\w+)//` | select invoice; select cancel_service; select marzban_panel; read service_other; ManagePanel->DataUser; DataUser(); step->home — remoceserviceadmin-<id_invoice> approve pro-rata: credit computed remainder, RemoveUser, cancel_service accept, invoice removebyadmin (see Checklist) | `admin_remove_request_decide` | 1 |
| 6490 | `admin.php:6490` | `($DataUserOut['data_limit'] == null)` | bot flow control only (see block) — inner pro-rata branch: DataUser data_limit=null (time-only remainder) | `admin_remove_request_decide` | 1 |
| 6498 | `admin.php:6498` | `($DataUserOut['expire'] == null)` | update user.Balance; update cancel_service.status; update invoice.status; select user; ManagePanel->RemoveUser; RemoveUser() — inner pro-rata branch: DataUser expire=null (volume-only remainder) | `admin_remove_request_decide` | 1 |
| 6542 | `admin.php:6542` | `callback~/remoceserviceadminmanual-(\w+)//` | update user.Processing_value; update cancel_service.status; update invoice.status; select invoice; select cancel_service; select marzban_panel; ManagePanel->RemoveUser — remoceserviceadminmanual-<id_invoice> approve-manual: RemoveUser+accept first, step->getpricebackremove | `admin_remove_request_decide` | 1 |
| 6563 | `admin.php:6563` | `step:getpricebackremove` | update user.Balance; select invoice; select user; step->home — manual refund amount step: user.Balance += <digits text> direct update (no BalanceLog in bot) | `admin_remove_request_decide` | 1 |
| 6584 | `admin.php:6584` | `callback:settimecornremovevolume` | step->getcronvolumere | `admin_cron_times_set` | 3 |
| 6587 | `admin.php:6587` | `step:getcronvolumere` | update setting.cronvolumere; step->home | `admin_cron_times_set` | 3 |
| 6595 | `admin.php:6595` | `callback:setting_on_holdcron` | step->on_hold_day | `admin_cron_times_set` | 3 |
| 6598 | `admin.php:6598` | `step:on_hold_day` | update setting.on_hold_day; step->home; step->getdaycron | `admin_cron_times_set` | 3 |
| 6610 | `admin.php:6610` | `step:getdaycron` | update setting.removedayc; step->home | `admin_cron_times_set` | 3 |
| 6618 | `admin.php:6618` | `text:keyboard.editEducation` | step->getnameforedite | `admin_articles_*` | 2 |
| 6621 | `admin.php:6621` | `step:getnameforedite` | update user.Processing_value; step->home | `admin_articles_*` | 2 |
| 6625 | `admin.php:6625` | `text:keyboard.editName` | step->changenamehelp | `admin_articles_*` | 2 |
| 6628 | `admin.php:6628` | `step:changenamehelp` | update help.name_os; step->home | `admin_articles_*` | 2 |
| 6636 | `admin.php:6636` | `text:keyboard.editCategory` | step->changecategoryhelp | `admin_articles_*` | 2 |
| 6639 | `admin.php:6639` | `step:changecategoryhelp` | update help.category; step->home | `admin_articles_*` | 2 |
| 6647 | `admin.php:6647` | `text:keyboard.editDescription` | step->changedeshelp | `admin_articles_*` | 2 |
| 6650 | `admin.php:6650` | `step:changedeshelp` | update help.Description_os; step->home | `admin_articles_*` | 2 |
| 6654 | `admin.php:6654` | `text:keyboard.editMedia` | step->changemedia | `admin_articles_*` | 2 |
| 6657 | `admin.php:6657` | `step:changemedia` | update help.Media_os; update help.type_Media_os | `admin_articles_*` | 2 |
| 6662 | `admin.php:6662` | `($video)` | update help.Media_os; update help.type_Media_os; step->home | `admin_articles_*` | 2 |
| 6669 | `admin.php:6669` | `text:keyboard.disableShowCard` | step->showcardallusers | `admin_articles_*` | 2 |
| 6672 | `admin.php:6672` | `step:showcardallusers` | update user.cardpayment; update setting.showcard; step->home | `admin_articles_*` | 2 |
| 6682 | `admin.php:6682` | `(intval($text) == 2)` | update user.cardpayment; update setting.showcard | `admin_articles_*` | 2 |
| 6688 | `admin.php:6688` | `text:keyboard.enableShowCard` | update user.cardpayment; update setting.showcard | `admin_articles_*` | 2 |
| 6692 | `admin.php:6692` | `text:keyboard.renewalMethod` | step->updateextendmethod | `admin_settings_*` | 2 |
| 6695 | `admin.php:6695` | `step:updateextendmethod` | update marzban_panel.Methodextend; select marzban_panel; step->home | `admin_settings_*` | 2 |
| 6712 | `admin.php:6712` | `text:/token2` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head — bot-only credential mint, no miniapp counterpart | `OUT:bot-only Token-API credential mint (/token2 writes api/hash.txt and sends token in chat; §B.3 forbids exposing/minting via miniapp admin)` | 3 |
| 6718 | `admin.php:6718` | `text:keyboard.activateWebPanel` | update admin.username; update admin.password **[CREDENTIAL §B.3 write-only]** — web-panel credential activation | `OUT:web-panel account activation (sets admin.username/password for web panel login; panel session surface, not miniapp admin data)` | 3 |
| 6723 | `admin.php:6723` | `callback~/addordermanualـ(\w+)//` | update user.Processing_value; step->getusernameconfig | `admin_manual_order_create` | 2 |
| 6728 | `admin.php:6728` | `step:getusernameconfig` | update user.Processing_value_one; read invoice; step->getnamepanelconfig | `admin_manual_order_create` | 2 |
| 6743 | `admin.php:6743` | `step:getnamepanelconfig` | update user.Processing_value_tow; step->stependforaddorder | `admin_manual_order_create` | 2 |
| 6747 | `admin.php:6747` | `step:stependforaddorder` | update user.Processing_value_four; select marzban_panel; select user; read product; step->home; step->confirmaddorder | `admin_manual_order_create` | 2 |
| 6779 | `admin.php:6779` | `step:confirmaddorder` | update invoice.user_info; update user.Processing_value_four; INSERT INTO invoice; select marzban_panel; select user; read product; ManagePanel->DataUser | `admin_manual_order_create` | 2 |
| 6909 | `admin.php:6909` | `text:keyboard.minBulkBalance` | select shopSetting; step->minbalancebulk | `admin_users_mass_balance` | 2 |
| 6914 | `admin.php:6914` | `step:minbalancebulk` | update shopSetting.value; step->home | `admin_users_mass_balance` | 2 |
| 6918 | `admin.php:6918` | `callback~/showcarduser-(.*)//` | update user.cardpayment | `admin_card_settings_*` | 2 |
| 6923 | `admin.php:6923` | `callback~/carduserhide-(.*)//` | update user.cardpayment | `admin_card_settings_*` | 2 |
| 6927 | `admin.php:6927` | `text:keyboard.deleteCardNumber` | step->getcardremove | `admin_settings_*` | 2 |
| 6930 | `admin.php:6930` | `step:getcardremove` | DELETE FROM card_number; read card_number; step->home | `admin_settings_*` | 2 |
| 6936 | `admin.php:6936` | `callback~/rejectrequesta_(\w+)//` | UPDATE Requestagent SET; select Requestagent; addBalance() | `admin_agents_*` | 2 |
| 6961 | `admin.php:6961` | `callback~/addagentrequest_(\w+)//` | update Requestagent.status; update Requestagent.type; update user.agent; update user.expire; select Requestagent | `admin_agents_*` | 2 |
| 7019 | `admin.php:7019` | `callback~/^setagenttype_(n\|n2)_(\w+)//` | update user.agent; update Requestagent.type; select Requestagent | `admin_agents_*` | 2 |
| 7066 | `admin.php:7066` | `text:keyboard.apiIranPay4` | step->apiiranpay4 **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 7070 | `admin.php:7070` | `step:apiiranpay4` | update PaySetting.ValuePay; step->home **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 7074 | `admin.php:7074` | `text:keyboard.endpointIranPay4` | step->endpointiranpay4 | `admin_gateway_settings_set` | 3 |
| 7078 | `admin.php:7078` | `step:endpointiranpay4` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 3 |
| 7095 | `admin.php:7095` | `text:keyboard.minAmountIranPay4` | step->getmainiranpay4 | `admin_gateway_settings_set` | 3 |
| 7098 | `admin.php:7098` | `step:getmainiranpay4` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 3 |
| 7102 | `admin.php:7102` | `text:keyboard.maxAmountIranPay4` | step->getmaaxiranpay4 | `admin_gateway_settings_set` | 3 |
| 7105 | `admin.php:7105` | `step:getmaaxiranpay4` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 3 |
| 7109 | `admin.php:7109` | `text:keyboard.dailyLimitIranPay4` | step->getdailyiranpay4 | `admin_gateway_settings_set` | 3 |
| 7112 | `admin.php:7112` | `step:getdailyiranpay4` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 3 |
| 7120 | `admin.php:7120` | `text:keyboard.cashbackIranPay4` | step->getcashiranpay4 | `admin_gateway_settings_set` | 3 |
| 7123 | `admin.php:7123` | `step:getcashiranpay4` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 3 |
| 7127 | `admin.php:7127` | `text:keyboard.setEducationIranPay4` | step->helpiranpay4 | `admin_gateway_settings_set` | 3 |
| 7130 | `admin.php:7130` | `step:helpiranpay4` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 3 |
| 7134 | `admin.php:7134` | `text:API T` | select PaySetting; step->apiternado **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 7139 | `admin.php:7139` | `step:apiternado` | update PaySetting.ValuePay; step->home **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 7143 | `admin.php:7143` | `text:keyboard.inboundDeactivate` | step->getprotocoldisable | `admin_gateway_settings_set` | 3 |
| 7146 | `admin.php:7146` | `step:getprotocoldisable` | update user.Processing_value_one; step->getInbounddisable | `admin_gateway_settings_set` | 3 |
| 7170 | `admin.php:7170` | `step:getInbounddisable` | update marzban_panel.inbound_deactive; step->home | `admin_gateway_settings_set` | 3 |
| 7175 | `admin.php:7175` | `text:Admin.report` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_bot_optimize` | 3 |
| 7185 | `admin.php:7185` | `callback:optimizebot` | DELETE FROM invoice; DELETE FROM Payment_report; DELETE FROM logs_api; read invoice; read Payment_report; read logs_api | `admin_cron_times_set` | 3 |
| 7218 | `admin.php:7218` | `callback:setlowbalancealert` | step->getlowbalancealert | `admin_cron_times_set` | 3 |
| 7221 | `admin.php:7221` | `step:getlowbalancealert` | update setting.balance_value_alert; step->home | `admin_cron_times_set` | 3 |
| 7229 | `admin.php:7229` | `callback:settimecornvolume` | step->getvolumewarn | `admin_cron_times_set` | 3 |
| 7232 | `admin.php:7232` | `step:getvolumewarn` | update setting.volumewarn; step->home | `admin_cron_times_set` | 3 |
| 7240 | `admin.php:7240` | `text:keyboard.manualCreateConfig` | savedata(Processing_value); step->getusernameconfigcr | `admin_manual_configs_*` | 2 |
| 7244 | `admin.php:7244` | `step:getusernameconfigcr` | update user.Processing_value_one; step->getcountcreate | `admin_manual_configs_*` | 2 |
| 7252 | `admin.php:7252` | `step:getcountcreate` | savedata(Processing_value); step->getvolumesconfig | `admin_manual_configs_*` | 2 |
| 7264 | `admin.php:7264` | `step:getvolumesconfig` | update user.Processing_value_tow; step->gettimeaccount | `admin_manual_configs_*` | 2 |
| 7272 | `admin.php:7272` | `step:gettimeaccount` | update invoice.user_info; update user.Processing_value; select marzban_panel; ManagePanel->createUser; step->home | `admin_manual_configs_*` | 2 |
| 7351 | `admin.php:7351` | `callback:bakcnode` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_nodes_*` | 3 |
| 7389 | `admin.php:7389` | `callback~/^node_(.*)//` | update user.Processing_value_one | `admin_nodes_*` | 3 |
| 7443 | `admin.php:7443` | `callback:changecoefficient` | step->getusage_coefficient | `admin_nodes_*` | 3 |
| 7454 | `admin.php:7454` | `step:getusage_coefficient` | step->home | `admin_nodes_*` | 3 |
| 7472 | `admin.php:7472` | `callback:changenamenode` | step->getnamenode | `admin_nodes_*` | 3 |
| 7483 | `admin.php:7483` | `step:getnamenode` | step->home | `admin_nodes_*` | 3 |
| 7497 | `admin.php:7497` | `callback:changeipnode` | step->getipnodeset | `admin_nodes_*` | 3 |
| 7508 | `admin.php:7508` | `step:getipnodeset` | step->home | `admin_nodes_*` | 3 |
| 7522 | `admin.php:7522` | `callback:reconnectnode` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_nodes_*` | 3 |
| 7533 | `admin.php:7533` | `callback:removenode` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_nodes_*` | 3 |
| 7544 | `admin.php:7544` | `text:keyboard.cronStatus` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head — cron status menu render (cronStatusMenu) | `admin_cron_status` | 3 |
| 7547 | `admin.php:7547` | `(in_array($datain, ["cronstatus_refresh", "cronstatus_fix"]) && $adminrulecheck['rule'] == "administrator")` | activecron() — cronstatus_fix->activecron() (+cronstatus_refresh render); single-op fix per A3 | `admin_cron_fix` | 3 |
| 7553 | `admin.php:7553` | `text:keyboard.financial` | update PaySetting.ValuePay | `admin_gateways_list` | 2 |
| 7559 | `admin.php:7559` | `text:keyboard.renewalCashback` | step->getpricecashback | `admin_gateways_list` | 2 |
| 7562 | `admin.php:7562` | `step:getpricecashback` | savedata(Processing_value); step->getagent | `admin_gateways_list` | 2 |
| 7570 | `admin.php:7570` | `step:getagent` | update shopSetting.value; select shopSetting; step->home | `admin_gateways_list` | 2 |
| 7585 | `admin.php:7585` | `callback:paygwlist` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_gateway_settings_set` | 2 |
| 7587 | `admin.php:7587` | `callback~/^paygw(toggle)?-(\w+)$//` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 7599 | `admin.php:7599` | `text:keyboard.cashbackCartToCart` | step->getcashcart | `admin_gateway_settings_set` | 2 |
| 7602 | `admin.php:7602` | `step:getcashcart` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 7610 | `admin.php:7610` | `text:keyboard.cashbackAqayePardakht` | step->getcashahaypar | `admin_gateway_settings_set` | 2 |
| 7613 | `admin.php:7613` | `step:getcashahaypar` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 7621 | `admin.php:7621` | `text:keyboard.feeStatusIranPay2` | update PaySetting.ValuePay; select PaySetting | `admin_gateway_settings_set` | 2 |
| 7634 | `admin.php:7634` | `text:keyboard.feeAmountIranPay2` | step->getfeeiranpay2 | `admin_gateway_settings_set` | 2 |
| 7638 | `admin.php:7638` | `step:getfeeiranpay2` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 7647 | `admin.php:7647` | `text:keyboard.cashbackIranPay2` | step->getcashiranpay2 | `admin_gateway_settings_set` | 2 |
| 7650 | `admin.php:7650` | `step:getcashiranpay2` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 7658 | `admin.php:7658` | `text:keyboard.cashbackIranPay3` | step->getcashiranpay3 | `admin_gateway_settings_set` | 2 |
| 7661 | `admin.php:7661` | `step:getcashiranpay3` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 7669 | `admin.php:7669` | `text:keyboard.cashbackIranPay1` | step->getcashiranpay1 | `admin_gateway_settings_set` | 2 |
| 7672 | `admin.php:7672` | `step:getcashiranpay1` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 7680 | `admin.php:7680` | `text:keyboard.cashbackPlisio` | step->getcashplisio | `admin_gateway_settings_set` | 2 |
| 7683 | `admin.php:7683` | `step:getcashplisio` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 7691 | `admin.php:7691` | `text:keyboard.cashbackNowPayment` | step->getcashnowpayment | `admin_gateway_settings_set` | 2 |
| 7694 | `admin.php:7694` | `step:getcashnowpayment` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 7702 | `admin.php:7702` | `text:keyboard.cashbackZarinPal` | step->getcashzarinpal | `admin_gateway_settings_set` | 2 |
| 7705 | `admin.php:7705` | `step:getcashzarinpal` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 7713 | `admin.php:7713` | `text:keyboard.cashbackVariza` | step->getcashvariza | `admin_gateway_settings_set` | 2 |
| 7716 | `admin.php:7716` | `step:getcashvariza` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 7724 | `admin.php:7724` | `text:keyboard.addConfig` | read product; savedata(Processing_value); step->getnameproduct | `admin_manual_configs_*` | 2 |
| 7748 | `admin.php:7748` | `step:getnameproduct` | select product; savedata(Processing_value); step->getconfigtext | `admin_manual_configs_*` | 2 |
| 7761 | `admin.php:7761` | `step:getconfigtext` | update user.Processing_value; INSERT INTO manualsell; select marzban_panel; step->home | `admin_manual_configs_*` | 2 |
| 7783 | `admin.php:7783` | `text:Admin.config` | select marzban_panel; read manualsell; step->getnameremove | `admin_manual_configs_*` | 2 |
| 7806 | `admin.php:7806` | `step:getnameremove` | DELETE FROM manualsell; read manualsell; step->home | `admin_manual_configs_*` | 2 |
| 7812 | `admin.php:7812` | `text:keyboard.changeLocationPrice` | step->setpricechangelocation | `admin_panels_*` | 2 |
| 7815 | `admin.php:7815` | `step:setpricechangelocation` | update marzban_panel.priceChangeloc; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 7820 | `admin.php:7820` | `text:keyboard.extraVolumePrice` | step->GetPriceExtra | `admin_panels_*` | 2 |
| 7823 | `admin.php:7823` | `step:GetPriceExtra` | savedata(Processing_value); step->gettypeextra | `admin_panels_*` | 2 |
| 7832 | `admin.php:7832` | `step:gettypeextra` | update marzban_panel.priceextravolume; update user.Processing_value; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 7853 | `admin.php:7853` | `text:keyboard.customVolumePrice` | step->GetPricecustomvo | `admin_panels_*` | 2 |
| 7856 | `admin.php:7856` | `step:GetPricecustomvo` | savedata(Processing_value); step->gettypeextracustom | `admin_panels_*` | 2 |
| 7865 | `admin.php:7865` | `step:gettypeextracustom` | update marzban_panel.pricecustomvolume; update user.Processing_value; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 7886 | `admin.php:7886` | `text:keyboard.extraTimePrice` | step->GetPricetimeextra | `admin_panels_*` | 2 |
| 7889 | `admin.php:7889` | `step:GetPricetimeextra` | savedata(Processing_value); step->gettypeextratime | `admin_panels_*` | 2 |
| 7898 | `admin.php:7898` | `step:gettypeextratime` | update marzban_panel.priceextratime; update user.Processing_value; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 7919 | `admin.php:7919` | `text:keyboard.customTimePrice` | step->GetPriceExtratime | `admin_panels_*` | 2 |
| 7922 | `admin.php:7922` | `step:GetPriceExtratime` | savedata(Processing_value); step->gettypeextratimecustom | `admin_panels_*` | 2 |
| 7931 | `admin.php:7931` | `step:gettypeextratimecustom` | update marzban_panel.pricecustomtime; update user.Processing_value; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 7952 | `admin.php:7952` | `text:keyboard.showCartAfterFirstPay` | select PaySetting | `admin_panels_*` | 2 |
| 7962 | `admin.php:7962` | `callback:onpayverify` | update PaySetting.ValuePay; select PaySetting | `admin_panels_*` | 2 |
| 7973 | `admin.php:7973` | `callback:offpayverify` | update PaySetting.ValuePay; select PaySetting | `admin_panels_*` | 2 |
| 7984 | `admin.php:7984` | `text:keyboard.editConfig` | select marzban_panel; read manualsell; step->getnameedit | `admin_panels_*` | 2 |
| 8007 | `admin.php:8007` | `step:getnameedit` | update user.Processing_value_one; step->home | `admin_panels_*` | 2 |
| 8011 | `admin.php:8011` | `text:keyboard.configDetails` | step->getcontentedit | `admin_panels_*` | 2 |
| 8014 | `admin.php:8014` | `step:getcontentedit` | update manualsell.contentrecord; step->home | `admin_panels_*` | 2 |
| 8018 | `admin.php:8018` | `text:keyboard.increaseGroupPrice` | step->getaddpricepeoductloc | `admin_panels_*` | 2 |
| 8021 | `admin.php:8021` | `step:getaddpricepeoductloc` | savedata(Processing_value); step->getagentaddpriceproduct | `admin_panels_*` | 2 |
| 8025 | `admin.php:8025` | `step:getagentaddpriceproduct` | savedata(Processing_value); step->home | `admin_panels_*` | 2 |
| 8037 | `admin.php:8037` | `callback~/^typeaddprice_(\w+)//` | savedata(Processing_value); step->getaddpricepeoduct | `admin_panels_*` | 2 |
| 8047 | `admin.php:8047` | `step:getaddpricepeoduct` | read product; step->home | `admin_panels_*` | 2 |
| 8073 | `admin.php:8073` | `text:keyboard.decreaseGroupPrice` | step->getlowpricepeoductloc | `admin_panels_*` | 2 |
| 8076 | `admin.php:8076` | `step:getlowpricepeoductloc` | savedata(Processing_value); step->getkampricepeoductloc | `admin_panels_*` | 2 |
| 8080 | `admin.php:8080` | `step:getkampricepeoductloc` | savedata(Processing_value); step->getkampricepeoduct | `admin_panels_*` | 2 |
| 8084 | `admin.php:8084` | `step:getkampricepeoduct` | UPDATE product SET; read product; step->home | `admin_panels_*` | 2 |
| 8105 | `admin.php:8105` | `text:keyboard.minAmountCartToCart` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_gateway_settings_set` | 2 |
| 8107 | `admin.php:8107` | `text:keyboard.maxAmountCartToCart` | step->getmaxcart | `admin_gateway_settings_set` | 2 |
| 8110 | `admin.php:8110` | `step:getmaxcart` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8118 | `admin.php:8118` | `text:keyboard.minAmountPlisio` | step->getmainplisio | `admin_gateway_settings_set` | 2 |
| 8121 | `admin.php:8121` | `step:getmainplisio` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8129 | `admin.php:8129` | `text:keyboard.maxAmountPlisio` | step->getmaxplisio | `admin_gateway_settings_set` | 2 |
| 8132 | `admin.php:8132` | `step:getmaxplisio` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8140 | `admin.php:8140` | `text:keyboard.minAmountCryptoOffline` | step->getmaindigitaltron | `admin_gateway_settings_set` | 2 |
| 8143 | `admin.php:8143` | `step:getmaindigitaltron` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8151 | `admin.php:8151` | `text:keyboard.maxAmountCryptoOffline` | step->getmaxdigitaltron | `admin_gateway_settings_set` | 2 |
| 8154 | `admin.php:8154` | `step:getmaxdigitaltron` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8162 | `admin.php:8162` | `text:keyboard.minAmountIranPay1` | step->getmainiranpay1 | `admin_gateway_settings_set` | 2 |
| 8165 | `admin.php:8165` | `step:getmainiranpay1` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8173 | `admin.php:8173` | `text:keyboard.maxAmountIranPay1` | step->getmaaxiranpay1 | `admin_gateway_settings_set` | 2 |
| 8176 | `admin.php:8176` | `step:getmaaxiranpay1` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8184 | `admin.php:8184` | `text:keyboard.minAmountIranPay2` | step->getmainiranpay2 | `admin_gateway_settings_set` | 2 |
| 8187 | `admin.php:8187` | `step:getmainiranpay2` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8195 | `admin.php:8195` | `text:keyboard.maxAmountIranPay2` | step->getmaaxiranpay2 | `admin_gateway_settings_set` | 2 |
| 8198 | `admin.php:8198` | `step:getmaaxiranpay2` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8206 | `admin.php:8206` | `text:keyboard.minAmountAqayePardakht` | step->getmainaqayepardakht | `admin_gateway_settings_set` | 2 |
| 8209 | `admin.php:8209` | `step:getmainaqayepardakht` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8217 | `admin.php:8217` | `text:keyboard.maxAmountAqayePardakht` | step->getmaaxaqayepardakht | `admin_gateway_settings_set` | 2 |
| 8220 | `admin.php:8220` | `step:getmaaxaqayepardakht` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8228 | `admin.php:8228` | `text:keyboard.minAmountZarinPal` | step->getmainaqzarinpal | `admin_gateway_settings_set` | 2 |
| 8231 | `admin.php:8231` | `step:getmainaqzarinpal` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8239 | `admin.php:8239` | `text:keyboard.maxAmountZarinPal` | step->getmaaxzarinpal | `admin_gateway_settings_set` | 2 |
| 8242 | `admin.php:8242` | `step:getmaaxzarinpal` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8250 | `admin.php:8250` | `text:keyboard.minAmountVariza` | step->getmainvariza | `admin_gateway_settings_set` | 2 |
| 8253 | `admin.php:8253` | `step:getmainvariza` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8261 | `admin.php:8261` | `text:keyboard.maxAmountVariza` | step->getmaaxvariza | `admin_gateway_settings_set` | 2 |
| 8264 | `admin.php:8264` | `step:getmaaxvariza` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8272 | `admin.php:8272` | `callback:walletaddress` | select PaySetting; step->walletaddresssiranpay | `admin_gateway_settings_set` | 3 |
| 8277 | `admin.php:8277` | `step:walletaddresssiranpay` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 3 |
| 8281 | `admin.php:8281` | `text:keyboard.apiIranPay` | select PaySetting; step->apiiranpay **[CREDENTIAL §B.3 write-only]** — read/entry only, no credential write in this row (credential write is :8286, Phase 3) | `admin_gateway_settings_set` | 2 |
| 8286 | `admin.php:8286` | `step:apiiranpay` | update PaySetting.ValuePay; step->home **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 8290 | `admin.php:8290` | `text:keyboard.minAmountIranPay3` | step->minbalanceiranpay | `admin_gateway_settings_set` | 2 |
| 8293 | `admin.php:8293` | `step:minbalanceiranpay` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8301 | `admin.php:8301` | `text:keyboard.maxAmountIranPay3` | step->maxbalanceiranpay | `admin_gateway_settings_set` | 2 |
| 8304 | `admin.php:8304` | `step:maxbalanceiranpay` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8312 | `admin.php:8312` | `text:keyboard.minCustomVolume` | step->GetmaineExtra | `admin_panels_*` | 2 |
| 8315 | `admin.php:8315` | `step:GetmaineExtra` | savedata(Processing_value); step->gettypeextramain | `admin_panels_*` | 2 |
| 8324 | `admin.php:8324` | `step:gettypeextramain` | update marzban_panel.mainvolume; update user.Processing_value; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 8339 | `admin.php:8339` | `text:keyboard.maxCustomVolume` | step->GetmaxeExtra | `admin_panels_*` | 2 |
| 8342 | `admin.php:8342` | `step:GetmaxeExtra` | savedata(Processing_value); step->gettypeextramax | `admin_panels_*` | 2 |
| 8351 | `admin.php:8351` | `step:gettypeextramax` | update marzban_panel.maxvolume; update user.Processing_value; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 8366 | `admin.php:8366` | `text:keyboard.minCustomTime` | step->Getmaintime | `admin_panels_*` | 2 |
| 8369 | `admin.php:8369` | `step:Getmaintime` | savedata(Processing_value); step->gettypeextramaintime | `admin_panels_*` | 2 |
| 8378 | `admin.php:8378` | `step:gettypeextramaintime` | update marzban_panel.maintime; update user.Processing_value; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 8393 | `admin.php:8393` | `text:keyboard.maxCustomTime` | step->Getmaxtime | `admin_panels_*` | 2 |
| 8396 | `admin.php:8396` | `step:Getmaxtime` | savedata(Processing_value); step->gettypeextramaxtime | `admin_panels_*` | 2 |
| 8405 | `admin.php:8405` | `step:gettypeextramaxtime` | update marzban_panel.maxtime; update user.Processing_value; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 8420 | `admin.php:8420` | `text:keyboard.addDepartment` | step->getidadmindep | `admin_departments_*` | 2 |
| 8423 | `admin.php:8423` | `step:getidadmindep` | savedata(Processing_value); step->getdeparteman | `admin_departments_*` | 2 |
| 8431 | `admin.php:8431` | `step:getdeparteman` | INSERT INTO departman; step->home | `admin_departments_*` | 2 |
| 8439 | `admin.php:8439` | `text:keyboard.deleteDepartment` | select departman; step->getremovedep | `admin_departments_*` | 2 |
| 8447 | `admin.php:8447` | `step:getremovedep` | DELETE FROM departman; read departman; step->home | `admin_departments_*` | 2 |
| 8453 | `admin.php:8453` | `text:keyboard.serviceSettings` | step->getservceid | `admin_settings_*` | 2 |
| 8457 | `admin.php:8457` | `step:getservceid` | update marzban_panel.proxies; step->home | `admin_settings_*` | 2 |
| 8466 | `admin.php:8466` | `text:keyboard.setSupportId` | step->idsupportset | `admin_gateway_settings_set` | 2 |
| 8470 | `admin.php:8470` | `step:idsupportset` | update setting.id_support; step->home | `admin_gateway_settings_set` | 2 |
| 8474 | `admin.php:8474` | `text:keyboard.setEducationCartToCart` | step->gethelpcart | `admin_gateway_settings_set` | 2 |
| 8477 | `admin.php:8477` | `step:gethelpcart` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8488 | `admin.php:8488` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8495 | `admin.php:8495` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8508 | `admin.php:8508` | `text:keyboard.setEducationNowPayment` | step->gethelpnowpayment | `admin_gateway_settings_set` | 2 |
| 8511 | `admin.php:8511` | `step:gethelpnowpayment` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8522 | `admin.php:8522` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8529 | `admin.php:8529` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8542 | `admin.php:8542` | `text:keyboard.setEducationPlisio` | step->gethelpplisio | `admin_gateway_settings_set` | 2 |
| 8545 | `admin.php:8545` | `step:gethelpplisio` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8556 | `admin.php:8556` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8563 | `admin.php:8563` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8576 | `admin.php:8576` | `text:keyboard.setEducationIranPay1` | step->gethelpiranpay1 | `admin_gateway_settings_set` | 2 |
| 8579 | `admin.php:8579` | `step:gethelpiranpay1` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8590 | `admin.php:8590` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8597 | `admin.php:8597` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8610 | `admin.php:8610` | `text:keyboard.setEducationIranPay2` | step->helpiranpay2 | `admin_gateway_settings_set` | 2 |
| 8613 | `admin.php:8613` | `step:helpiranpay2` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8624 | `admin.php:8624` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8631 | `admin.php:8631` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8644 | `admin.php:8644` | `text:keyboard.setEducationIranPay3` | step->helpiranpay3 | `admin_gateway_settings_set` | 2 |
| 8647 | `admin.php:8647` | `step:helpiranpay3` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8658 | `admin.php:8658` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8665 | `admin.php:8665` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8678 | `admin.php:8678` | `text:keyboard.setEducationAqayePardakht` | step->helpaqayepardakht | `admin_gateway_settings_set` | 2 |
| 8681 | `admin.php:8681` | `step:helpaqayepardakht` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8692 | `admin.php:8692` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8699 | `admin.php:8699` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8712 | `admin.php:8712` | `text:keyboard.setEducationZarinPal` | step->helpzarinpal | `admin_gateway_settings_set` | 2 |
| 8715 | `admin.php:8715` | `step:helpzarinpal` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8726 | `admin.php:8726` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8733 | `admin.php:8733` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8746 | `admin.php:8746` | `text:keyboard.setEducationVariza` | step->helpvariza | `admin_gateway_settings_set` | 2 |
| 8749 | `admin.php:8749` | `step:helpvariza` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8760 | `admin.php:8760` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8767 | `admin.php:8767` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8780 | `admin.php:8780` | `text:keyboard.setEducationCryptoOffline` | step->helpofflinearze | `admin_gateway_settings_set` | 2 |
| 8783 | `admin.php:8783` | `step:helpofflinearze` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8794 | `admin.php:8794` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 8801 | `admin.php:8801` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 8814 | `admin.php:8814` | `text:keyboard.agentMembershipFee` | step->getpricereqagent | `admin_settings_*` | 2 |
| 8817 | `admin.php:8817` | `step:getpricereqagent` | update setting.agentreqprice; step->home | `admin_settings_*` | 2 |
| 8825 | `admin.php:8825` | `text:keyboard.autoConfirmNoCheck` | select PaySetting | `admin_settings_*` | 2 |
| 8835 | `admin.php:8835` | `callback:onauto` | update PaySetting.ValuePay; select PaySetting | `admin_settings_*` | 2 |
| 8846 | `admin.php:8846` | `callback:offauto` | update PaySetting.ValuePay; select PaySetting | `admin_settings_*` | 2 |
| 8857 | `admin.php:8857` | `callback~/transferaccount_(\w+)//` | update user.Processing_value; step->getidfortransfers | `admin_settings_*` | 2 |
| 8862 | `admin.php:8862` | `step:getidfortransfers` | update user.id; update Payment_report.id_user; update invoice.id_user; update support_message.iduser; update service_other.id_user; update Giftcodeconsumed.id_user; DELETE FROM user | `admin_settings_*` | 2 |
| 8882 | `admin.php:8882` | `text:keyboard.qrBackground` | step->getimagebackgroundqr | `admin_panels_*` | 2 |
| 8885 | `admin.php:8885` | `step:getimagebackgroundqr` | step->home | `admin_panels_*` | 2 |
| 8900 | `admin.php:8900` | `text:keyboard.setProtocolInbound` | step->setinboundandprotocol | `admin_panels_*` | 2 |
| 8908 | `admin.php:8908` | `step:setinboundandprotocol` | select marzban_panel | `admin_panels_*` | 2 |
| 8929 | `admin.php:8929` | `($key == "trojan")` | bot flow control only (see block) | `admin_panels_*` | 2 |
| 8931 | `admin.php:8931` | `($key == "wireguard")` | bot flow control only (see block) | `admin_panels_*` | 2 |
| 8935 | `admin.php:8935` | `($key == "hysteria")` | update marzban_panel.inbounds; update marzban_panel.proxies | `admin_panels_*` | 2 |
| 8964 | `admin.php:8964` | `($key == "trojan")` | update marzban_panel.inbounds; update marzban_panel.proxies | `admin_panels_*` | 2 |
| 8977 | `admin.php:8977` | `($panel['type'] == "ibsng" \\|\\| $panel['type'] == "mikrotik")` | update marzban_panel.proxies | `admin_panels_*` | 2 |
| 8981 | `admin.php:8981` | `($panel['type'] == "x-ui_single")` | update marzban_panel.inbounds | `admin_panels_*` | 2 |
| 8999 | `admin.php:8999` | `($panel['type'] == "wg_mate")` | update marzban_panel.proxies | `admin_panels_*` | 2 |
| 9007 | `admin.php:9007` | `($panel['type'] == "nexora")` | update marzban_panel.proxies | `admin_panels_*` | 2 |
| 9015 | `admin.php:9015` | `($panel['type'] == "rebecca")` | update marzban_panel.proxies; step->home | `admin_panels_*` | 2 |
| 9027 | `admin.php:9027` | `text:keyboard.renewalStatus` | select marzban_panel | `admin_panels_*` | 2 |
| 9037 | `admin.php:9037` | `callback:on_extend` | update marzban_panel.status_extend; select marzban_panel | `admin_panels_*` | 2 |
| 9048 | `admin.php:9048` | `callback:off_extend` | update marzban_panel.status_extend; select marzban_panel | `admin_panels_*` | 2 |
| 9059 | `admin.php:9059` | `callback~/confirmchannel-(\w+)//` | update user.joinchannel; select user | `admin_channels_*` | 2 |
| 9068 | `admin.php:9068` | `callback~/zerobalance-(\w+)//` | update user.Balance; select user — zerobalance-<id> per-user: user.Balance='0' direct, NO BalanceLog (miniapp zero must log via deduct path — recorded deviation) | `admin_user_balance_adjust` | 1 |
| 9073 | `admin.php:9073` | `callback~/removeadmin_(\w+)//` | DELETE FROM admin; read admin | `admin_accounts_*` | 2 |
| 9089 | `admin.php:9089` | `callback~/activeconfig-(\w+)//` | update user.checkstatus; select user — activeconfig-<user_id>: user.checkstatus='1' queued-enable flag (NOT panel/invoice toggle — see Checklist §I.8) | `OUT:deferred (queued per-user activeconfig toggle; no frozen Phase 1 payload — Phase 2 deferred, §I.8)` | 2 |
| 9098 | `admin.php:9098` | `callback~/disableconfig-(\w+)//` | update user.checkstatus; select user — disableconfig-<user_id>: user.checkstatus='2' queued-disable flag, busy-guard checkstatus!=0 (NOT panel Change_status — see Checklist §I.8) | `OUT:deferred (queued per-user disableconfig toggle; no frozen Phase 1 payload — Phase 2 deferred, §I.8)` | 2 |
| 9108 | `admin.php:9108` | `text:keyboard.hidePanelForUser` | step->getuserhide | `admin_user_hide_panel` | 1 |
| 9111 | `admin.php:9111` | `step:getuserhide` | update marzban_panel.hide_user; select marzban_panel; step->home — getuserhide step: marzban_panel.hide_user JSON += <user id> for Processing_value panel (see Checklist hide-panel; frozen payload needs panel_name) | `admin_user_hide_panel` | 1 |
| 9127 | `admin.php:9127` | `text:keyboard.removeFromHiddenList` | step->getuserhideforremove | `admin_panels_*` | 2 |
| 9130 | `admin.php:9130` | `step:getuserhideforremove` | update marzban_panel.hide_user; select marzban_panel; step->home — getuserhideforremove step: marzban_panel.hide_user JSON -= <user id> (panel-scoped unhide; Phase 2 panels group) | `admin_panels_*` | 2 |
| 9158 | `admin.php:9158` | `text:keyboard.hidePanelForTier` | step->gettierhide | `admin_panels_*` | 2 |
| 9161 | `admin.php:9161` | `step:gettierhide` | update marzban_panel.hide_tiers; select marzban_panel; step->home | `admin_panels_*` | 2 |
| 9177 | `admin.php:9177` | `callback:lotterysettings` | step->home | `admin_settings_*` | 2 |
| 9181 | `admin.php:9181` | `callback~/^lottery-(\w+)$//` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_settings_*` | 2 |
| 9186 | `admin.php:9186` | `callback~/^lotteryprize-(one\|tow\|theree)$//` | update user.Processing_value; step->getlotteryprize | `admin_settings_*` | 2 |
| 9190 | `admin.php:9190` | `step:getlotteryprize` | update setting.Lottery_prize; step->home | `admin_settings_*` | 2 |
| 9201 | `admin.php:9201` | `callback:affiliatesettings` | step->home | `admin_settings_*` | 2 |
| 9205 | `admin.php:9205` | `callback~/^affiliate-(commission\|firstbuy\|startgift)$//` | select affiliates | `admin_settings_*` | 2 |
| 9215 | `admin.php:9215` | `callback~/^affiliate-(percent\|giftamount\|banner)$//` | savedata(Processing_value) | `admin_settings_*` | 2 |
| 9224 | `admin.php:9224` | `(in_array($user['step'], ["setpercentage", "getdiscont", "setbanner"]))` | update setting.affiliatespercentage | `admin_settings_*` | 2 |
| 9231 | `admin.php:9231` | `step:getdiscont` | update affiliates.price_Discount; update affiliates.id_media; update affiliates.description; step->home | `admin_settings_*` | 2 |
| 9240 | `admin.php:9240` | `callback:affiliate-rewardconfig` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_settings_*` | 2 |
| 9252 | `admin.php:9252` | `callback~/^affiliate-reward(toggle\|threshold\|volume\|time)$//` | update setting.referral_rewards; savedata(Processing_value) | `admin_settings_*` | 2 |
| 9269 | `admin.php:9269` | `(in_array($user['step'], ['getreferralthreshold', 'getreferrerewardvolume', 'getreferrerewardtime']))` | update setting.referral_rewards; step->home | `admin_settings_*` | 2 |
| 9281 | `admin.php:9281` | `callback:wheelsettings` | step->home | `admin_settings_*` | 2 |
| 9285 | `admin.php:9285` | `callback~/^wheel-(\w+)$//` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_settings_*` | 2 |
| 9290 | `admin.php:9290` | `callback:wheelprize` | savedata(Processing_value); step->getpricewheel | `admin_settings_*` | 2 |
| 9294 | `admin.php:9294` | `step:getpricewheel` | update setting.wheelـluck_price; step->home | `admin_settings_*` | 2 |
| 9303 | `admin.php:9303` | `text:keyboard.pendingReceipts` | read Payment_report — pendingReceipts list: Payment_report cart-to-cart + waiting + main-bot | `admin_receipts_list` | 1 |
| 9332 | `admin.php:9332` | `callback:removeresid` | UPDATE Payment_report SET — removeresid (all): bulk payment_Status=reject, dec_not_confirmed='remove_all' for waiting cart-to-cart main-bot | `admin_receipt_reject` | 1 |
| 9338 | `admin.php:9338` | `callback~/showinfopay_(\w+)//` | select Payment_report; admin_payment_is_main_bot() — showinfopay_<id_order> detail incl duplicate-match fields when flagged | `admin_receipts_list` | 1 |
| 9364 | `admin.php:9364` | `text:keyboard.setInbound` | step->getdatainboundproduct | `admin_panels_*` | 2 |
| 9367 | `admin.php:9367` | `step:getdatainboundproduct` | select marzban_panel | `admin_panels_*` | 2 |
| 9389 | `admin.php:9389` | `($key == "wireguard")` | bot flow control only (see block) | `admin_panels_*` | 2 |
| 9393 | `admin.php:9393` | `($key == "hysteria")` | UPDATE product SET | `admin_panels_*` | 2 |
| 9410 | `admin.php:9410` | `($marzban_list_get['type'] == "marzneshin")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panels_*` | 2 |
| 9417 | `admin.php:9417` | `($marzban_list_get['type'] == "x-ui_single")` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_panels_*` | 2 |
| 9434 | `admin.php:9434` | `($marzban_list_get['type'] == "ibsng" \\|\\| $marzban_list_get['type'] == "mikrotik")` | UPDATE product SET; step->home | `admin_panels_*` | 2 |
| 9448 | `admin.php:9448` | `callback~/extendadmin_(\w+)//` | update user.Processing_value_one; select invoice; ManagePanel->DataUser; DataUser(); savedata(Processing_value); step->gettimecustomvolomforextendadmin — extendadmin_ entry / '/extend ' text: invoice+DataUser guards, step->gettimecustomvolomforextendadmin | `admin_service_extend` | 1 |
| 9475 | `admin.php:9475` | `step:gettimecustomvolomforextendadmin` | select invoice; select marzban_panel; savedata(Processing_value); step->getvolumecustomuserforextendadmin — extend volume step: savedata volume=<digits> | `admin_service_extend` | 1 |
| 9487 | `admin.php:9487` | `step:getvolumecustomuserforextendadmin` | update invoice.name_product; update invoice.price_product; update invoice.Volume; update invoice.Service_time; select invoice; select marzban_panel; step->home — extend days step: invoice Volume/Service_time/name/price intermediate updates, confirm keyboard | `admin_service_extend` | 1 |
| 9521 | `admin.php:9521` | `callback~/^confirmserivceadmin-(.*)//` | update invoice.Status; INSERT INTO service_other; select invoice; select marzban_panel; ManagePanel->extend — confirmserivceadmin- clone source: allowlist, ManagePanel->extend(Methodextend,...), service_other extend_user_by_admin id_user=acting admin, Status->active (see Checklist) | `admin_service_extend` | 1 |
| 9585 | `admin.php:9585` | `callback~/removeresid_(\w+)//` | DELETE FROM Payment_report; read Payment_report; read invoice — removeresid_<id_order>: DELETE Payment_report row main-bot (proposed Phase 2 endpoint, not frozen Phase 1) | `admin_receipt_delete` | 2 |
| 9627 | `admin.php:9627` | `callback~/vieworderuser_(\w+)//` | update user.pagenumber; read invoice | `admin_services_list` | 1 |
| 9675 | `admin.php:9675` | `callback~/next_pageinvoice_(\w+)//` | update user.pagenumber; select invoice; read invoice | `admin_services_list` | 1 |
| 9730 | `admin.php:9730` | `callback~/previous_pageinvoice_(\w+)//` | update user.pagenumber; select invoice; read invoice | `admin_services_list` | 1 |
| 9784 | `admin.php:9784` | `callback:cartuserlist` | update user.pagenumber; read user | `admin_users_list` | 1 |
| 9837 | `admin.php:9837` | `callback:next_pageusercart` | update user.pagenumber; select user; read user | `admin_users_list` | 1 |
| 9890 | `admin.php:9890` | `callback:previous_pageusercart` | update user.pagenumber; read user | `admin_users_list` | 1 |
| 9941 | `admin.php:9941` | `callback~/createbot_(\w+)//` | select botsaz; savedata(Processing_value); step->gettokenbot **[CREDENTIAL §B.3 write-only]** — entry only, no credential write in this row (token step :9953 is Phase 3) | `admin_agents_*` | 2 |
| 9953 | `admin.php:9953` | `step:gettokenbot` | select botsaz; savedata(Processing_value) collecting bot token; step->getadminidbot **[CREDENTIAL §B.3 write-only]** — credential collection/write step → Phase 3 | `admin_agents_*` | 3 |
| 9969 | `admin.php:9969` | `step:getadminidbot` | INSERT INTO botsaz (bot_token + webhook_secret); step->home **[CREDENTIAL §B.3 write-only]** — credential write → Phase 3 | `admin_agents_*` | 3 |
| 10015 | `admin.php:10015` | `callback~/removebotsell_(\w+)//` | DELETE FROM botsaz; select botsaz; read botsaz **[CREDENTIAL §B.3 write-only]** — row removal, no secret value written (agents Phase 2) | `admin_agents_*` | 2 |
| 10030 | `admin.php:10030` | `callback~/setvolumesrc_(\w+)//` | savedata(Processing_value); step->getpricevolumesrc | `admin_agents_*` | 2 |
| 10035 | `admin.php:10035` | `step:getpricevolumesrc` | update botsaz.setting; select botsaz; step->home | `admin_agents_*` | 2 |
| 10046 | `admin.php:10046` | `callback~/settimepricesrc_(\w+)//` | savedata(Processing_value); step->getpricetimesrc | `admin_agents_*` | 2 |
| 10051 | `admin.php:10051` | `step:getpricetimesrc` | update botsaz.setting; select botsaz; step->home; step->getdaywarn | `admin_agents_*` | 2 |
| 10066 | `admin.php:10066` | `step:getdaywarn` | update setting.daywarn; step->home | `admin_agents_*` | 2 |
| 10074 | `admin.php:10074` | `callback:linkappsetting` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_app_buttons_*` | 2 |
| 10076 | `admin.php:10076` | `text:keyboard.addApp` | step->getnamebtnapp | `admin_app_buttons_*` | 2 |
| 10079 | `admin.php:10079` | `step:getnamebtnapp` | savedata(Processing_value); step->geturlbtnapp | `admin_app_buttons_*` | 2 |
| 10087 | `admin.php:10087` | `step:geturlbtnapp` | INSERT INTO app; step->home | `admin_app_buttons_*` | 2 |
| 10099 | `admin.php:10099` | `text:keyboard.deleteApp` | step->getnameappforremove | `admin_app_buttons_*` | 2 |
| 10102 | `admin.php:10102` | `step:getnameappforremove` | DELETE FROM app; read app; step->home | `admin_app_buttons_*` | 2 |
| 10108 | `admin.php:10108` | `text:keyboard.panelFeatureStatus` | update marzban_panel.subvip; select marzban_panel | `admin_panels_*` | 2 |
| 10259 | `admin.php:10259` | `callback~/^editpanel-(.*)-(.*)-(.*)//` | update marzban_panel.config | `admin_panels_*` | 2 |
| 10270 | `admin.php:10270` | `($type == "sublink")` | update marzban_panel.sublink | `admin_panels_*` | 2 |
| 10277 | `admin.php:10277` | `($type == "statusbuy")` | update marzban_panel.status | `admin_panels_*` | 2 |
| 10284 | `admin.php:10284` | `($type == "statustest")` | update marzban_panel.TestAccount | `admin_panels_*` | 2 |
| 10291 | `admin.php:10291` | `($type == "connecton")` | update marzban_panel.conecton | `admin_panels_*` | 2 |
| 10298 | `admin.php:10298` | `($type == "stautsextend")` | update marzban_panel.status_extend | `admin_panels_*` | 2 |
| 10305 | `admin.php:10305` | `($type == "changeloc")` | update marzban_panel.changeloc | `admin_panels_*` | 2 |
| 10312 | `admin.php:10312` | `($type == "inbocunddisable")` | update marzban_panel.inboundstatus | `admin_panels_*` | 2 |
| 10319 | `admin.php:10319` | `($type == "subvip")` | update marzban_panel.subvip | `admin_panels_*` | 2 |
| 10326 | `admin.php:10326` | `($type == "extravol")` | update marzban_panel.extravol_status | `admin_panels_*` | 2 |
| 10329 | `admin.php:10329` | `($type == "extratime")` | update marzban_panel.extratime_status | `admin_panels_*` | 2 |
| 10332 | `admin.php:10332` | `($type == "customstatusf")` | update marzban_panel.customvolume; select marzban_panel | `admin_panels_*` | 2 |
| 10342 | `admin.php:10342` | `($type == "customstatusn")` | update marzban_panel.customvolume; select marzban_panel | `admin_panels_*` | 2 |
| 10352 | `admin.php:10352` | `($type == "customstatusn2")` | update marzban_panel.customvolume; select marzban_panel | `admin_panels_*` | 2 |
| 10362 | `admin.php:10362` | `($type == "on_hold_Test")` | update marzban_panel.on_hold_test; select marzban_panel | `admin_panels_*` | 2 |
| 10502 | `admin.php:10502` | `text:keyboard.minAmountStar` | step->getmainaqstar | `admin_gateway_settings_set` | 2 |
| 10505 | `admin.php:10505` | `step:getmainaqstar` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 10513 | `admin.php:10513` | `text:keyboard.maxAmountStar` | step->maxbalancestar | `admin_gateway_settings_set` | 2 |
| 10516 | `admin.php:10516` | `step:maxbalancestar` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 10524 | `admin.php:10524` | `text:keyboard.minAmountNowPayment` | step->getmainaqnowpayment | `admin_gateway_settings_set` | 2 |
| 10527 | `admin.php:10527` | `step:getmainaqnowpayment` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 10535 | `admin.php:10535` | `text:keyboard.maxAmountNowPayment` | step->maxbalancenowpayment | `admin_gateway_settings_set` | 2 |
| 10538 | `admin.php:10538` | `step:maxbalancenowpayment` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 10546 | `admin.php:10546` | `text:keyboard.setEducationStar` | step->gethelpstar | `admin_gateway_settings_set` | 2 |
| 10549 | `admin.php:10549` | `step:gethelpstar` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 10560 | `admin.php:10560` | `($photo)` | update PaySetting.ValuePay | `admin_gateway_settings_set` | 2 |
| 10567 | `admin.php:10567` | `($video)` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 10580 | `admin.php:10580` | `text:keyboard.cashbackStar` | step->chashbackstar | `admin_gateway_settings_set` | 2 |
| 10583 | `admin.php:10583` | `step:chashbackstar` | update PaySetting.ValuePay; step->home | `admin_gateway_settings_set` | 2 |
| 10591 | `admin.php:10591` | `text:keyboard.quickSetVolumePrice` | step->getpricef | `admin_panels_*` | 2 |
| 10594 | `admin.php:10594` | `step:getpricef` | savedata(Processing_value); step->getpricnn | `admin_panels_*` | 2 |
| 10602 | `admin.php:10602` | `step:getpricnn` | savedata(Processing_value); step->getpricnn2 | `admin_panels_*` | 2 |
| 10610 | `admin.php:10610` | `step:getpricnn2` | update marzban_panel.pricecustomvolume; step->home | `admin_panels_*` | 2 |
| 10624 | `admin.php:10624` | `text:keyboard.quickSetTimePrice` | step->getpriceftime | `admin_panels_*` | 2 |
| 10627 | `admin.php:10627` | `step:getpriceftime` | savedata(Processing_value); step->getpricnntime | `admin_panels_*` | 2 |
| 10635 | `admin.php:10635` | `step:getpricnntime` | savedata(Processing_value); step->getpricnn2time | `admin_panels_*` | 2 |
| 10643 | `admin.php:10643` | `step:getpricnn2time` | update marzban_panel.pricecustomtime; step->home | `admin_panels_*` | 2 |
| 10657 | `admin.php:10657` | `callback:changeloclimit` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_settings_*` | 2 |
| 10659 | `admin.php:10659` | `text:keyboard.generalLimit` | step->limitchangeall | `admin_settings_*` | 2 |
| 10663 | `admin.php:10663` | `step:limitchangeall` | update setting.limitnumber; step->home | `admin_settings_*` | 2 |
| 10669 | `admin.php:10669` | `text:keyboard.freeLimit` | step->limitfreechangefree | `admin_settings_*` | 2 |
| 10673 | `admin.php:10673` | `step:limitfreechangefree` | update setting.limitnumber; step->home | `admin_settings_*` | 2 |
| 10679 | `admin.php:10679` | `text:keyboard.resetAllUsersLimit` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_settings_*` | 2 |
| 10688 | `admin.php:10688` | `callback:reasetchangeloc` | update user.limitchangeloc | `admin_settings_*` | 2 |
| 10691 | `admin.php:10691` | `callback~/changeloclimitbyuser_(\w+)//` | savedata(Processing_value); step->getlimitchangenewbyuser — changeloclimitbyuser_<id> entry: savedata id_user, step->getlimitchangenewbyuser | `admin_user_location_limit` | 1 |
| 10696 | `admin.php:10696` | `step:getlimitchangenewbyuser` | update user.limitchangeloc; step->home — per-user limit step: user.limitchangeloc=<digits> (see Checklist location-limit) | `admin_user_location_limit` | 1 |
| 10709 | `admin.php:10709` | `callback~/hidepanel_(\w+)//` | savedata(Processing_value); step->getpanelhidebotsaz — hidepanel_<agent user id> entry: botsaz.hide_panel panel-name list (agent bot scope, distinct from admin_user_hide_panel) | `admin_agents_*` | 2 |
| 10714 | `admin.php:10714` | `text:/finish` | step->home — '/finish' terminator of botsaz hide-panel wizard, step->home | `admin_agents_*` | 2 |
| 10717 | `admin.php:10717` | `step:getpanelhidebotsaz` | update botsaz.hide_panel; select botsaz — getpanelhidebotsaz: botsaz.hide_panel JSON += panel name for agent id_user | `admin_agents_*` | 2 |
| 10730 | `admin.php:10730` | `callback~/removehide_(\w+)//` | select botsaz; savedata(Processing_value); step->getremovehidepanel — removehide_<agent id> entry: list botsaz.hide_panel | `admin_agents_*` | 2 |
| 10753 | `admin.php:10753` | `text:/remove` | step->home — '/remove' terminator of botsaz unhide wizard, step->home | `admin_agents_*` | 2 |
| 10756 | `admin.php:10756` | `step:getremovehidepanel` | update botsaz.hide_panel; select botsaz — getremovehidepanel: botsaz.hide_panel JSON -= panel name | `admin_agents_*` | 2 |
| 10777 | `admin.php:10777` | `callback:voloume_or_day_all` | step->getpanelgift | `admin_settings_*` | 2 |
| 10787 | `admin.php:10787` | `step:getpanelgift` | select marzban_panel; savedata(Processing_value); step->home | `admin_settings_*` | 2 |
| 10804 | `admin.php:10804` | `callback~/typegift_(\w+)//` | savedata(Processing_value); step->getvaluegift | `admin_settings_*` | 2 |
| 10814 | `admin.php:10814` | `step:getvaluegift` | savedata(Processing_value); step->gettextgift | `admin_settings_*` | 2 |
| 10822 | `admin.php:10822` | `step:gettextgift` | savedata(Processing_value); step->home | `admin_settings_*` | 2 |
| 10834 | `admin.php:10834` | `callback:startgift` | read invoice | `admin_settings_*` | 2 |
| 10854 | `admin.php:10854` | `callback:cancel_gift` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_settings_*` | 2 |
| 10863 | `admin.php:10863` | `callback~/expireset_(\w+)//` | savedata(Processing_value); step->gettime_expire_agent | `admin_agents_*` | 2 |
| 10868 | `admin.php:10868` | `step:gettime_expire_agent` | update user.expire; step->home | `admin_agents_*` | 2 |
| 10878 | `admin.php:10878` | `text:keyboard.groupShowCard` | step->getlistidcart — batch card-visibility entry (ask user ids) | `admin_card_settings_*` | 2 |
| 10881 | `admin.php:10881` | `step:getlistidcart` | update user.cardpayment — sets cardpayment='1' for each existing id in the pasted list (skips unknown ids) | `admin_card_settings_*` | 2 |
| 10895 | `admin.php:10895` | `text:keyboard.exportActiveCardUsers` | select user; sendDocument() | `admin_export_create` | 3 |
| 10905 | `admin.php:10905` | `callback~/changestatusadmin_(\w+)//` | select invoice; ManagePanel->DataUser; DataUser() — changestatusadmin_<id_invoice> confirm prompt: DataUser status on_hold/Unsuccessful/active guards | `admin_service_disable` | 1 |
| 10942 | `admin.php:10942` | `callback~/confirmaccountdisableadmin_(\w+)//` | update invoice.Status; select invoice; select marzban_panel; ManagePanel->Change_status; ManagePanel->DataUser; Change_status(); DataUser() — confirmaccountdisableadmin_: panel Change_status FIRST, then invoice.Status active\|disablebyadmin from re-read DataUser (see Checklist) | `admin_service_disable` | 1 |
| 10966 | `admin.php:10966` | `callback~/removefull-(.*)//` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head — removefull-<id_invoice> confirm prompt only | `admin_service_hard_delete` | 1 |
| 10979 | `admin.php:10979` | `callback~/confirmremovefulls-(.*)//` | DELETE FROM invoice; select invoice; read invoice — confirmremovefulls-: DELETE invoice row, NO panel call in bot (miniapp MUST panel-first per spec §B.4 deviation) | `admin_service_hard_delete` | 1 |
| 10994 | `admin.php:10994` | `text:keyboard.addCategory` | step->getremarkcategory | `admin_categories_*` | 2 |
| 10997 | `admin.php:10997` | `step:getremarkcategory` | INSERT INTO category; UPDATE category SET; step->home | `admin_categories_*` | 2 |
| 11004 | `admin.php:11004` | `text:keyboard.deleteCategory` | step->removecategory | `admin_categories_*` | 2 |
| 11007 | `admin.php:11007` | `step:removecategory` | DELETE FROM category; read category; step->home | `admin_categories_*` | 2 |
| 11013 | `admin.php:11013` | `text:keyboard.hidePanel` | step->getlistpanel | `admin_products_*` | 2 |
| 11020 | `admin.php:11020` | `text:/end_hide` | step->home | `admin_products_*` | 2 |
| 11023 | `admin.php:11023` | `step:getlistpanel` | update product.hide_panel; select product | `admin_products_*` | 2 |
| 11035 | `admin.php:11035` | `text:keyboard.deleteAllHiddenPanels` | update product.hide_panel | `admin_products_*` | 2 |
| 11038 | `admin.php:11038` | `text:keyboard.reWebhookAgentBots` | update botsaz.webhook_secret; select botsaz **[CREDENTIAL §B.3 write-only]** | `admin_agents_*` | 3 |
| 11054 | `admin.php:11054` | `callback~/statuscronuser-(.*)//` | update user.status_cron; select user | `admin_settings_*` | 2 |
| 11064 | `admin.php:11064` | `text:keyboard.manageCategory` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_categories_*` | 2 |
| 11066 | `admin.php:11066` | `text:keyboard.backToShopMenu` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_categories_*` | 2 |
| 11068 | `admin.php:11068` | `callback:backproductadmin` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_categories_*` | 2 |
| 11070 | `admin.php:11070` | `text:keyboard.editCategoryMenu` | step->editcategory_name | `admin_categories_*` | 2 |
| 11073 | `admin.php:11073` | `step:editcategory_name` | savedata(Processing_value); step->get_name_new_category | `admin_categories_*` | 2 |
| 11077 | `admin.php:11077` | `step:get_name_new_category` | update category.remark; update product.category; step->home | `admin_categories_*` | 2 |
| 11083 | `admin.php:11083` | `callback:zerobalance` | update user.pagenumber; read user — zerobalance list: user WHERE Balance < 0 (sic: negative, not zero), 10/page | `admin_users_list` | 1 |
| 11132 | `admin.php:11132` | `callback:next_pageuserzero` | update user.pagenumber; select user; read user — next_pageuserzero paging (Balance<0) | `admin_users_list` | 1 |
| 11192 | `admin.php:11192` | `callback:previous_pageuserzero` | update user.pagenumber; read user — previous_pageuserzero paging (Balance<0) | `admin_users_list` | 1 |
| 11250 | `admin.php:11250` | `text:keyboard.editApp` | step->edit_app | `admin_app_buttons_*` | 2 |
| 11253 | `admin.php:11253` | `step:edit_app` | savedata(Processing_value); step->get_new_lin_app | `admin_app_buttons_*` | 2 |
| 11257 | `admin.php:11257` | `step:get_new_lin_app` | update app.link; step->home | `admin_app_buttons_*` | 2 |
| 11262 | `admin.php:11262` | `text:keyboard.autoConfirmNoCheckTime` | step->gettimeauto | `admin_deposit_settings_*` | 2 |
| 11265 | `admin.php:11265` | `step:gettimeauto` | update setting.timeauto_not_verify; step->home | `admin_deposit_settings_*` | 2 |
| 11273 | `admin.php:11273` | `text:keyboard.showFirstPurchase` | select marzban_panel; read product | `admin_settings_*` | 2 |
| 11293 | `admin.php:11293` | `callback~/status_on_buy-(.*)-(.*)//` | UPDATE product SET; select marzban_panel; read product | `admin_settings_*` | 2 |
| 11326 | `admin.php:11326` | `callback~/^status_sale-(.+)$//` | update product.status_product; select product; select marzban_panel; read product | `admin_settings_*` | 2 |
| 11354 | `admin.php:11354` | `text:keyboard.excludeUserAutoConfirm` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_deposit_settings_*` | 2 |
| 11356 | `admin.php:11356` | `text:keyboard.excludeUser` | step->getidExceptio | `admin_deposit_settings_*` | 2 |
| 11359 | `admin.php:11359` | `step:getidExceptio` | update PaySetting.ValuePay; select PaySetting; step->home | `admin_deposit_settings_*` | 2 |
| 11375 | `admin.php:11375` | `text:keyboard.removeUserFromList` | step->getidExceptioremove | `admin_deposit_settings_*` | 2 |
| 11378 | `admin.php:11378` | `step:getidExceptioremove` | update PaySetting.ValuePay; select PaySetting; step->home | `admin_deposit_settings_*` | 2 |
| 11401 | `admin.php:11401` | `text:keyboard.showUserList` | select PaySetting | `admin_deposit_settings_*` | 2 |
| 11414 | `admin.php:11414` | `text:keyboard.setApi` | select PaySetting; step->marchent_floypay **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 11419 | `admin.php:11419` | `step:marchent_floypay` | update PaySetting.ValuePay; step->home **[CREDENTIAL §B.3 write-only]** | `admin_gateway_settings_set` | 3 |
| 11423 | `admin.php:11423` | `text:keyboard.panelSetting` | select marzban_panel | `admin_panels_*` | 2 |
| 11446 | `admin.php:11446` | `callback~/set_panel_id_mirza:(.*):(.*)//` | update marzban_panel.inbounds | `admin_panels_*` | 2 |
| 11452 | `admin.php:11452` | `text:bottext.open_button` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_bot_texts_set` | 2 |
| 11455 | `admin.php:11455` | `callback:bt_close` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_bot_texts_set` | 2 |
| 11458 | `admin.php:11458` | `callback~/bt_lang:(.*)//` | renders bot menu/text only (sendmessage/Editmessagetext); no DB write in block head | `admin_bot_texts_set` | 2 |
| 11462 | `admin.php:11462` | `callback~/^bt_edit\\|([^\|]+)\\|(.+)$//` | savedata(Processing_value); step->get_new_text | `admin_bot_texts_set` | 2 |
| 11473 | `admin.php:11473` | `step:get_new_text` | update setting.text_edit; step->home | `admin_bot_texts_set` | 2 |
| 11531 | `admin.php:11531` | `callback~/^importapprove_(\d+)$//` | importSubApprove() | `admin_import_decide` | 2 |
| 11537 | `admin.php:11537` | `callback~/^importdeny_(\d+)$//` | importSubDeny() | `admin_import_decide` | 2 |
| 11543 | `admin.php:11543` | `callback:importlist` | read import_request | `admin_import_decide` | 2 |
| 11565 | `admin.php:11565` | `callback~/^importdetail_(\d+)$//` | select import_request | `admin_import_decide` | 2 |

## §B — Token API `api/*.php` (77 rows)

Logic reference only (spec §B.4): these handlers use the global Token header + `sendJsonResponse`/`exit` and are never called from miniapp; Phase 1/2/3 handlers adapt their logic. `api/miniapp.php` is the implementation target (not a source surface); `api/utils.php`, `api/index.php`, `api/verify.php`, `api/login_widget.php`, `api/widget_*.php` are auth/widget plumbing with no admin data action — **OUT:auth/widget plumbing, no admin surface** (Phase 1, recorded here so `api/*.php` is fully accounted for).

| # | Surface file:line | API trigger | Semantics | Miniapp endpoint / OUT(reason) | Phase |
|---|---|---|---|---|---|
| B1 | `api/users.php:31` | `action:users → usr_users()` | reads/validates via select() (see handler) | `admin_users_list` | 1 |
| B2 | `api/users.php:83` | `action:user → usr_user()` | reads/validates via select() (see handler) | `admin_user_detail` | 1 |
| B3 | `api/users.php:161` | `action:user_add → usr_user_add()` | INSERT IGNORE INTO user (api/users.php:161 handler `usr_user_add()`: Telegram `getChat` lookup, then creates user row) | `OUT:deferred (no frozen Phase 1 create-user endpoint)` | 2 |
| B4 | `api/users.php:229` | `action:block_user → usr_block_user()` | update user.description_blocking; update user.User_Status; sendmessage() | `admin_user_block` | 1 |
| B5 | `api/users.php:255` | `action:verify_user → usr_verify_user()` | update user.verify; sendmessage() | `admin_user_verify` | 1 |
| B6 | `api/users.php:274` | `action:change_status_user → usr_change_status_user()` | update user.checkstatus | `admin_settings_*` | 2 |
| B7 | `api/users.php:296` | `action:add_balance → usr_add_balance()` | addBalance(); log_balance_change(); sendmessage() | `admin_user_balance_adjust` | 1 |
| B8 | `api/users.php:338` | `action:withdrawal → usr_withdrawal()` | UPDATE user; sendmessage() | `admin_user_balance_adjust` | 1 |
| B9 | `api/users.php:363` | `action:accept_number → usr_accept_number()` | update user.number | `admin_user_confirm_phone` | 1 |
| B10 | `api/users.php:374` | `action:send_message → usr_send_message()` | sendmessage() | `admin_user_send_message` | 1 |
| B11 | `api/users.php:441` | `action:set_limit_test → usr_set_limit_test()` | UPDATE user | `admin_settings_*` | 2 |
| B12 | `api/users.php:461` | `action:transfer_account → usr_transfer_account()` | update user.id; update Payment_report.id_user; update invoice.id_user; update support_message.iduser; update service_other.id_user; update Giftcodeconsumed.id_user | `admin_settings_*` | 2 |
| B13 | `api/users.php:489` | `action:join_channel_exception → usr_join_channel_exception()` | update user.joinchannel | `admin_settings_*` | 2 |
| B14 | `api/users.php:500` | `action:cron_notif → usr_cron_notif()` | update user.status_cron | `admin_settings_*` | 2 |
| B15 | `api/users.php:512` | `action:manage_show_cart → usr_manage_show_cart()` | update user.cardpayment | `admin_card_settings_*` | 2 |
| B16 | `api/users.php:524` | `action:zero_balance → usr_zero_balance()` | update user.Balance | `admin_user_balance_adjust` | 1 |
| B17 | `api/users.php:535` | `action:affiliates_users → usr_affiliates_users()` | reads/validates via select() (see handler) | `admin_user_detail` | 1 |
| B18 | `api/users.php:560` | `action:remove_affiliates → usr_remove_affiliates()` | update user.affiliates; update user.affiliatescount | `admin_user_affiliates_remove` | 1 |
| B19 | `api/users.php:572` | `action:remove_affiliate_user → usr_remove_affiliate_user()` | update user.affiliates (`'0'` for the single target user) | `OUT:deferred (single-detach affiliates, Token-API twin of admin.php:4731; no frozen Phase 1 payload — Phase 2 deferred)` | 2 |
| B20 | `api/users.php:583` | `action:set_agent → usr_set_agent()` | update user.agent | `admin_agents_*` | 2 |
| B21 | `api/users.php:597` | `action:set_expire_agent → usr_set_expire_agent()` | update user.expire | `admin_agents_*` | 2 |
| B22 | `api/users.php:610` | `action:set_becoming_negative → usr_set_becoming_negative()` | update user.maxbuyagent | `admin_settings_*` | 2 |
| B23 | `api/users.php:622` | `action:set_percentage_discount → usr_set_percentage_discount()` | update user.pricediscount | `admin_discounts_*` | 2 |
| B24 | `api/users.php:634` | `action:active_bot_agent → usr_active_bot_agent()` | INSERT INTO botsaz (bot_token + webhook_secret) **[CREDENTIAL §B.3 write-only]** — credential write → Phase 3 | `admin_agents_*` | 3 |
| B25 | `api/users.php:708` | `action:remove_agent_bot → usr_remove_agent_bot()` | DELETE FROM botsaz **[CREDENTIAL §B.3 write-only]** | `admin_agents_*` | 2 |
| B26 | `api/users.php:732` | `action:set_price_volume_agent_bot → usr_set_price_volume_agent_bot()` | update botsaz.setting | `admin_agents_*` | 2 |
| B27 | `api/users.php:750` | `action:set_price_time_agent_bot → usr_set_price_time_agent_bot()` | update botsaz.setting | `admin_agents_*` | 2 |
| B28 | `api/users.php:768` | `action:SetPanelAgentShow → usr_SetPanelAgentShow()` | update botsaz.hide_panel | `admin_agents_*` | 2 |
| B29 | `api/users.php:780` | `action:SetLimitChangeLocation → usr_SetLimitChangeLocation()` | update user.limitchangeloc | `admin_user_location_limit` | 1 |
| B30 | `api/users.php:791` | `action:set_agent_limits → usr_set_agent_limits()` | UPDATE user | `admin_agents_*` | 2 |
| B31 | `api/invoice.php:21` | `action:invoices → inv_invoices()` | reads/validates via select() (see handler) | `admin_services_list` | 1 |
| B32 | `api/invoice.php:64` | `action:services → inv_services()` | reads/validates via select() (see handler) | `admin_services_list` | 1 |
| B33 | `api/invoice.php:106` | `action:invoice → inv_invoice()` | panel->DataUser | `admin_service_detail` | 1 |
| B34 | `api/invoice.php:141` | `action:remove_service → inv_remove_service()` | update invoice.Status; UPDATE user; panel->RemoveUser; RemoveUser() | `admin_service_remove_refund` | 1 |
| B35 | `api/invoice.php:172` | `action:invoice_add → inv_invoice_add()` | panel->DataUser; panel->createUser; sendmessage() | `admin_manual_order_create` | 2 |
| B36 | `api/invoice.php:254` | `action:change_status_config → inv_change_status_config()` | update invoice.Status; panel->DataUser; panel->Change_status | `admin_service_disable` | 1 |
| B37 | `api/invoice.php:282` | `action:extend_service_admin → inv_extend_service_admin()` | update invoice.Status; panel->extend; sendmessage() | `admin_service_extend` | 1 |
| B38 | `api/panels.php:62` | `action:panels → panel_panels()` | reads/validates via select() — read/list only, no credential write in this row (miniapp DTO masks secrets, §B.3) **[CREDENTIAL §B.3 write-only]** | `admin_panels_*` | 2 |
| B39 | `api/panels.php:108` | `action:panel → panel_panel()` | reads/validates via select() — read only, no credential write in this row (miniapp DTO masks secrets, §B.3) **[CREDENTIAL §B.3 write-only]** | `admin_panels_*` | 2 |
| B40 | `api/panels.php:137` | `action:panel_add → panel_panel_add()` | INSERT INTO marzban_panel (url_panel/username_panel/password_panel); UPDATE marzban_panel **[CREDENTIAL §B.3 write-only]** — credential write → Phase 3 | `admin_panels_*` | 3 |
| B41 | `api/panels.php:213` | `action:panel_edit → panel_panel_edit()` | update invoice.Service_location; UPDATE marzban_panel (editable columns incl. panel credentials) **[CREDENTIAL §B.3 write-only]** — credential write → Phase 3 | `admin_panels_*` | 3 |
| B42 | `api/panels.php:301` | `action:panel_delete → panel_panel_delete()` | DELETE FROM marzban_panel | `admin_panels_*` | 2 |
| B43 | `api/panels.php:325` | `action:set_inbounds → panel_set_inbounds()` | UPDATE marzban_panel | `admin_panels_*` | 2 |
| B44 | `api/panels.php:403` | `action:remove_inbounds → panel_remove_inbounds()` | UPDATE marzban_panel | `admin_panels_*` | 2 |
| B45 | `api/product.php:18` | `action:products → prod_products()` | reads/validates via select() (see handler) | `admin_products_*` | 2 |
| B46 | `api/product.php:64` | `action:product → prod_product()` | reads/validates via select() (see handler) | `admin_products_*` | 2 |
| B47 | `api/product.php:97` | `action:product_add → prod_product_add()` | UPDATE product | `admin_products_*` | 2 |
| B48 | `api/product.php:160` | `action:product_edit → prod_product_edit()` | update invoice.name_product; UPDATE product | `admin_products_*` | 2 |
| B49 | `api/product.php:229` | `action:product_delete → prod_product_delete()` | DELETE FROM product | `admin_products_*` | 2 |
| B50 | `api/product.php:252` | `action:set_inbounds → prod_set_inbounds()` | UPDATE product | `admin_panels_*` | 2 |
| B51 | `api/product.php:328` | `action:remove_inbounds → prod_remove_inbounds()` | UPDATE product | `admin_panels_*` | 2 |
| B52 | `api/category.php:17` | `action:categorys → cat_categorys()` | reads/validates via select() (see handler) | `admin_categories_*` | 2 |
| B53 | `api/category.php:58` | `action:category → cat_category()` | reads/validates via select() (see handler) | `admin_categories_*` | 2 |
| B54 | `api/category.php:82` | `action:category_add → cat_category_add()` | UPDATE category | `admin_categories_*` | 2 |
| B55 | `api/category.php:114` | `action:category_edit → cat_category_edit()` | UPDATE category | `admin_categories_*` | 2 |
| B56 | `api/category.php:153` | `action:category_delete → cat_category_delete()` | DELETE FROM category | `admin_categories_*` | 2 |
| B57 | `api/discount.php:18` | `action:discounts → disc_discounts()` | reads/validates via select() (see handler) | `admin_discounts_*` | 2 |
| B58 | `api/discount.php:59` | `action:discount → disc_discount()` | reads/validates via select() (see handler) | `admin_discounts_*` | 2 |
| B59 | `api/discount.php:83` | `action:discount_add → disc_discount_add()` | INSERT IGNORE INTO Discount (code, price, limituse, limitused=0) — handler `disc_discount_add()` api/discount.php:83 (duplicate-code count check first) | `admin_discounts_*` | 2 |
| B60 | `api/discount.php:125` | `action:discount_delete → disc_discount_delete()` | DELETE FROM Discount | `admin_discounts_*` | 2 |
| B61 | `api/discount.php:148` | `action:discount_sell_lists → disc_discount_sell_lists()` | reads/validates via select() (see handler) | `admin_discounts_*` | 2 |
| B62 | `api/discount.php:193` | `action:discount_sell → disc_discount_sell()` | reads/validates via select() (see handler) | `admin_discounts_*` | 2 |
| B63 | `api/discount.php:225` | `action:discount_sell_delete → disc_discount_sell_delete()` | DELETE FROM DiscountSell | `admin_discounts_*` | 2 |
| B64 | `api/discount.php:248` | `action:discount_sell_add → disc_discount_sell_add()` | INSERT IGNORE INTO DiscountSell (codeDiscount, price=percent, limitDiscount, usedDiscount=0, agent, usefirst, useuser, code_product, code_panel, time, type) — handler api/discount.php:248 | `admin_discounts_*` | 2 |
| B65 | `api/payment.php:19` | `action:payments → pay_payments()` | reads/validates via select() (see handler) | `admin_receipts_list` | 1 |
| B66 | `api/payment.php:61` | `action:payment → pay_payment()` | reads/validates via select() (see handler) | `admin_receipts_list` | 1 |
| B67 | `api/tickets.php:18` | `action:tickets → tck_list()` | reads/validates via select() (see handler) | `admin_support_replies` | 2 |
| B68 | `api/tickets.php:74` | `action:ticket_detail → tck_detail()` | reads/validates via select() (see handler) | `admin_support_replies` | 2 |
| B69 | `api/tickets.php:97` | `action:ticket_reply → tck_reply()` | UPDATE support_message; sendmessage() | `admin_support_replies` | 2 |
| B70 | `api/tickets.php:131` | `action:ticket_close → tck_close()` | UPDATE support_message | `admin_support_replies` | 2 |
| B71 | `api/settings.php:18` | `action:keyboard_set → setting_keyboard_set()` | update setting.keyboardmain | `admin_keyboard_set` | 3 |
| B72 | `api/settings.php:40` | `action:setting_info → setting_setting_info()` | reads/validates via select() (see handler) | `admin_settings_*` | 2 |
| B73 | `api/settings.php:61` | `action:save_setting_shop → setting_save_setting_shop()` | update shopSetting.value | `admin_settings_*` | 2 |
| B74 | `api/statbot.php:1` | `page:statbot` | page-level GET (no action dispatch); requireApiToken; returns `{count_user, count_agent (user WHERE agent!='f'), count_invoice}` | `admin_stats_overview` | 1 |
| B75 | `api/log.php:1` | `page:log` | page-level GET (no action dispatch); requireApiToken; returns the same `{count_user, count_agent (agent!='f'), count_invoice}` counts as statbot (no log rows) | `admin_stats_overview` | 1 |
| B76 | `api/keyboard.php:1` | `page:keyboard` | page-level GET (no action dispatch); requireApiTokenOrAdminSession; returns `setting.keyboardmain` as userlist plus the missing-default-keys keylist and textbotlang text | `admin_settings_*` | 2 |
| B77 | `api/service.php:29` | `action:services → svc_services()` | reads/validates via select() (see handler) | `admin_services_list` | 1 |

API count: 77 actions (api/users.php 30, invoice 7, panels 7, product 7, category 5, discount 8, payment 2, tickets 4, settings 3, service 1, statbot/log/keyboard 1 page-level each = 77). Note: `api/users.php user_add` (create user; handler INSERTs a new `user` row, api/users.php:161) has no frozen Phase 1 create-user action — Phase 2 `OUT:deferred (no frozen Phase 1 create-user endpoint)`: Phase 1 scope is read/operate on existing users (spec §B.4); user creation, if wanted, is a Phase 2 users-group decision, not silently added.

## §C — Web panel `panel/*.php` + `panel/agent/*` (45 rows)

The web panel stays as-is (spec Non-goals); rows map each page/action to the miniapp domain that mirrors it. `panel/settings.php save_miniapp_features` does **not** exist yet — it is Plan 1 Task 4 (T1 toggle), not a source row here. `panel/inc/*.php` (config/session bootstrap, layout head/foot, icons, agent helpers — 5 files) are **OUT:shared includes/bootstrap, no page/POST admin surface of their own** (accounted here, unnumbered, so the whole `panel/` tree is covered).

| # | Surface file:line | Panel trigger | Semantics | Miniapp endpoint / OUT(reason) | Phase |
|---|---|---|---|---|---|
| C1 | `panel/index.php:14` | dashboard page (GET) | counts user/invoice/Payment_report waiting, revenue active statuses, charts, recent invoice/user lists | `admin_stats_overview` | 1 |
| C2 | `panel/users.php:7` | users list page (GET search/status/role/sort/page) | SELECT user + blocked/agent counts | `admin_users_list` | 1 |
| C3 | `panel/user.php:13` | user detail page (GET id) | SELECT user, invoices(30), payments(20), referrals; status/role display | `admin_user_detail` | 1 |
| C4 | `panel/user.php:35` | POST action=add_balance (signed amount) | locked SELECT user FOR UPDATE, addBalance()/deductBalance(), log_balance_change(source manual), admin id from session | `admin_user_balance_adjust` | 1 |
| C5 | `panel/user.php:108` | POST action=set_role | UPDATE user SET agent=<f\|n\|n2> | `admin_agents_*` | 2 |
| C6 | `panel/user_action.php:42` | GET action=block&id (CSRF) | UPDATE user SET User_Status='block' (legacy 'active' normalized to 'Active' first, :36-37) | `admin_user_block` | 1 |
| C7 | `panel/user_action.php:52` | GET action=unblock&id (CSRF) | UPDATE user SET User_Status='Active' | `admin_user_block` | 1 |
| C8 | `panel/invoice.php:8` | invoices list (GET status/page) | SELECT invoice paged | `admin_services_list` | 1 |
| C9 | `panel/payment.php:7` | payments list (GET status/page) | SELECT Payment_report paged + paid sum/today count | `admin_receipts_list` | 1 |
| C10 | `panel/service.php:11` | service_other list (GET status/page) | SELECT service_other paged (extend/extra history) | `admin_service_detail` | 1 |
| C11 | `panel/product.php:6` | POST action=add | INSERT product (…hide_panel='{}',one_buy_status='0'), display_order=id, limit_ip | `admin_products_*` | 2 |
| C12 | `panel/product.php:35` | POST action=edit (+position) | UPDATE product SET name/price/volume/time/Location/agent/note/category/limit_ip; move_display_order | `admin_products_*` | 2 |
| C13 | `panel/product.php:70` | GET delete=<id> | DELETE product WHERE id | `admin_products_*` | 2 |
| C14 | `panel/category.php:6` | POST action=add | INSERT category(remark), display_order=id | `admin_categories_*` | 2 |
| C15 | `panel/category.php:30` | POST action=edit (+position) | UPDATE product.category (binary) + category.remark, move_display_order | `admin_categories_*` | 2 |
| C16 | `panel/category.php:68` | GET delete path in edit block | DELETE category if unused by product | `admin_categories_*` | 2 |
| C17 | `panel/settings.php:6` | POST action=change_password | admin.password password_hash(cost12) after verify (hash or legacy plaintext compare) **[CREDENTIAL]** | `OUT:web-panel session credential (panel login password; not miniapp admin data; §B.3 admin.password never exposed)` | 3 |
| C18 | `panel/settings.php:34` | POST action=save_allowed_ips | UPDATE setting.panel_allowed_ips | `admin_panels_*` | 2 |
| C19 | `panel/settings.php:61` | POST action=save_automation | update setting.owner_inactive_days/card_protect_content/browser_login_enabled/browser_login_bot_username/oidc_client_id/oidc_client_secret **[oidc_client_secret CREDENTIAL §B.3]** | `admin_settings_*` | 2 |
| C20 | `panel/settings.php:91` | POST action=save_switches | setting.Bot_Status botstatuson/off + PaySetting statuspayg onpayg/offpayg (tx, clearSelectCache) | `admin_settings_*` | 2 |
| C21 | `panel/settings.php:123` | POST action=save_cleanup | shopSetting statuscleanup/cleanupnotify + cleanup_days | `admin_settings_*` | 2 |
| C22 | `panel/settings.php:143` | POST action=save_panel_migrate | UPDATE setting.panel_migrate_status='1'\|'0' (gate for panel_migrate.php + Phase 3 miniapp) | `admin_panel_migrate_*` | 3 |
| C23 | `panel/settings.php:156` | POST action=save_discount | UPDATE DiscountSell SET time/limitDiscount WHERE codeDiscount (all rows with code) | `admin_discounts_*` | 2 |
| C24 | `panel/bottext.php:27` | POST texts[lang.key]=value (per-lang form) | writes overrides (see admin.php bottext flow; empty/'0' reset semantics in Checklist §I.13) | `admin_bot_texts_set` | 2 |
| C25 | `panel/keyboard.php:14` | POST save keyboard | update setting.keyboardmain JSON {keyboard:[[{text}…]]} | `admin_keyboard_set` | 3 |
| C26 | `panel/keyboard.php:48` | GET action=reaset (sic) | reset setting.keyboardmain to DEFAULT_MAIN_KEYBOARD | `admin_keyboard_set` | 3 |
| C27 | `panel/export.php:9` | GET export=payments&_csrf | SELECT Payment_report … ORDER BY time DESC LIMIT 50000; headers id_order/id_user/price/status/method/time/id_invoice/bot; formula-neutralize | `admin_export_create` | 3 |
| C28 | `panel/export.php:14` | GET export=users&_csrf | SELECT user … register DESC LIMIT 50000; register→Y/m/d H:i, Balance int-string; formula-neutralize | `admin_export_create` | 3 |
| C29 | `panel/export.php:25` | GET export=invoices&_csrf | SELECT invoice … time_sell DESC LIMIT 50000; time_sell→Y/m/d H:i, price int-string; formula-neutralize | `admin_export_create` | 3 |
| C30 | `panel/export.php:50` | GET export=summary&_csrf | stats: total users/users today/revenue active-set/active now/revenue today/pending waiting + GROUP BY status counts (Orders/Payments) | `admin_export_create` | 3 |
| C31 | `panel/panel_migrate.php:108` | POST action=migrate (mode=single) | gate panel_migrate_status='1' + CSRF; PanelMigrator->migrate(id_invoice,target_code,session admin,token16hex,{same_server_confirmed}) | `admin_panel_migrate_single` | 3 |
| C32 | `panel/panel_migrate.php:143` | POST action=bulk_dry_run | bulkDryRun(from_code,to_code,rebuild_from_invoice) — read-only preview | `admin_panel_migrate_bulk_dry_run` | 3 |
| C33 | `panel/panel_migrate.php:147` | POST action=bulk_run | cursor batch 20 from invoice WHERE Service_location=source ORDER BY time_sell,id_invoice; next_cursor=batch last id_invoice; batch_id hex16 if empty; per-item migrate(batch_id,same_server_confirmed,rebuild_from_invoice) | `admin_panel_migrate_bulk_run` | 3 |
| C34 | `panel/panel_migrate.php:149` | POST action=bulk_retry | latest service_other type=panel_migrate per invoice in batch_id; skip done/done_source_orphan; auto rebuild if source_removed; token reused | `admin_panel_migrate_bulk_retry` | 3 |
| C35 | `panel/login.php:12` | POST username/password (panel login) | admin row verify, legacy plaintext→password_hash upgrade **[CREDENTIAL]** | `OUT:web-panel authentication surface (miniapp uses bearer token + mini_admin_context; no miniapp counterpart)` | 1 |
| C36 | `panel/logout.php:8` | POST logout | session destroy | `OUT:web-panel authentication surface` | 1 |
| C37 | `panel/agent-login.php:36` | POST action=request (telegram_id) | agent code request; requires user.agent in (n,n2) and not blocked | `OUT:agent self-service panel login (representative session; spec §6 agents gain no admin access)` | 2 |
| C38 | `panel/agent-login.php:67` | POST action=verify (code) | agent session verify | `OUT:agent self-service panel login` | 2 |
| C39 | `panel/agent/index.php:29` | agent dashboard (GET) | agent-scoped invoice counts/balance/discount% (own bottype scope) | `OUT:agent self-service panel (admin equivalent is Phase 2 admin_agents_* stats from bot/API sources, not this panel)` | 2 |
| C40 | `panel/agent/customers.php:31` | agent customers list (GET page) | SELECT DISTINCT id_user FROM invoice JOIN botsaz ON bottype=bot_token | `OUT:agent self-service panel` | 2 |
| C41 | `panel/agent/customer.php:23` | agent customer detail (GET) | invoice list for id_user + agent_wallet_balance via botsaz username | `OUT:agent self-service panel` | 2 |
| C42 | `panel/agent/deposits.php:23` | agent deposits list (GET page) | Payment_report scoped by agent bottype | `OUT:agent self-service panel` | 2 |
| C43 | `panel/agent/settings.php:27` | POST form=namecustom | UPDATE user.namecustom (own rep row) | `OUT:agent self-service panel (own-profile edit)` | 2 |
| C44 | `panel/agent/settings.php:45` | POST form=prices | botsaz.setting prices merge (agent_price_keys, below-min guard, FOR UPDATE single row) — own bot prices | `OUT:agent self-service panel (own-bot pricing; administrator-side agent pricing is Phase 2 admin_agents_* from admin.php/api sources)` | 2 |
| C45 | `panel/agent/logout.php:11` | POST logout | agent session destroy | `OUT:agent self-service panel login` | 2 |

## §D — `index.php` (4 rows)

| # | Surface file:line | Trigger | Semantics | Miniapp endpoint / OUT(reason) | Phase |
|---|---|---|---|---|---|
| D1 | `index.php:1263` | callback removeauto-<id_invoice> → invoice.status='removebyuser' (:1272) | owner-checked RemoveUser + bustPanelDataCache + status removebyuser + report | `OUT:user self-service bot flow (spec Non-goals: bot removebyuser untouched; miniapp counterpart is Part A delete_service, not admin)` | 1 |
| D2 | `index.php:3258` | callback confirmremoveservices-<id_invoice>: INSERT IGNORE cancel_service(id_user,username,description='0',status='waiting') (:3275-3278); duplicate waiting guard (:3260-3268) | creates the remove-request consumed by admin_remove_request_decide | `admin_remove_requests` | 1 |
| D3 | `index.php:3332` | service view admin buttons remoceserviceadmin-<id>/rejectremoceserviceadmin-<id> in manageinvoice keyboard | entry point to decide branches (no list branch in admin.php) | `admin_remove_request_decide` | 1 |
| D4 | `index.php:3779,3807` | supportAuthorized administrator\|support ticket answer branches (if, not elseif; not in 786) | customer-bot support reply path | `OUT:user/support bot flow in customer surface (administrator support replies Phase 2 are sourced from admin.php Response_ :1934, not this file)` | 2 |

## OUT summary (all `OUT:` rows, with reasons)

- §A `admin.php`: 13 OUT rows — admin.php:571 (Phase 1); admin.php:594 (Phase 1); admin.php:605 (Phase 1); admin.php:616 (Phase 1); admin.php:628 (Phase 1); admin.php:633 (Phase 1); admin.php:2198 (Phase 2); admin.php:2200 (Phase 2); admin.php:4731 `OUT:deferred` single-detach (Phase 2); admin.php:9089 `OUT:deferred` queued activeconfig (Phase 2); admin.php:9098 `OUT:deferred` queued disableconfig (Phase 2); admin.php:6712 (Phase 3); admin.php:6718 (Phase 3).

- §B: auth/widget plumbing files listed in §B header (no rows counted) — OUT:auth/widget plumbing; plus 2 numbered `OUT:deferred` rows — B3 `api/users.php:161` user_add create-user (Phase 2, no frozen Phase 1 create-user endpoint) and B19 `api/users.php:572` single-detach affiliates (Phase 2, Token-API twin of admin.php:4731).

- §C: 12 OUT rows — web-panel auth/session (login/logout/change_password), agent self-service panel (all `panel/agent/*`), plus the unnumbered `panel/inc/*.php` shared-includes OUT in the §C intro (not a counted row), grouped reason: separate session surfaces; miniapp admin uses bearer + `mini_admin_context()` and spec §6 gives agents/sellers no admin access. Administrator-side equivalents (agents Phase 2, settings Phase 2) are sourced from `admin.php`/`api/*` rows, not from these panel files.

- §D: `index.php:1263` OUT:user self-service bot flow (`removebyuser` untouched); `index.php:3779,3807` OUT:customer-bot support flow (administrator replies sourced from admin.php:1934 Phase 2).


## §11 minor builder choices — decided rows

1. **Export filter set (spec §11.1): decided = kind only.** `panel/export.php` has no filters beyond `export=<kind>` (payments/users/invoices/summary) and the 50k cap; Phase 3 `admin_export_create` payload is `{kind, idempotency_key}` with the queries/headers/formatters copied verbatim (Checklist §I.14). No extra filter is invented.

2. **Panel-migrate action names (spec §11.2): decided** mirroring `panel/panel_migrate.php` POST `action` values: `admin_panel_migrate_single` (=`migrate`), `admin_panel_migrate_bulk_run` (=`bulk_run`), `admin_panel_migrate_bulk_retry` (=`bulk_retry`), `admin_panel_migrate_bulk_dry_run` (=`bulk_dry_run`, read-only). Batch 20, `panel_migrate_status` gate, cursor/`batch_id`/`same_server_confirmed`/`rebuild_from_invoice` parameters mirror 1:1 (Checklist §I.15).


## Verification (counts reproduced from sources)

- `grep -c elseif admin.php` → 786; `grep -n elseif admin.php | wc -l` → 786 (§A rows = 786).

- §A phases: 1=104 2=605 3=77. §B rows=77 (phases 1=23 2=50 3=4). §C rows=45 (OUT rows=12, plus unnumbered `panel/inc` OUT in §C intro). §D rows=4.

- Frozen endpoints: see coverage table above (28/28 present; 2 sourced outside `admin.php` as documented).

