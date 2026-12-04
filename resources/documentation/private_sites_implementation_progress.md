# Private Sites — Implementation Progress

**Purpose:** resumable progress log for implementing `private_sites_concept.md` in the Serveronet client.
**Branch:** `private-sites` · **Status: P1 complete · P2 pending items in §3.9**

If this file disagrees with the code, the code wins — update this file.

---

## 0. How to resume

1. Read `resources/documentation/private_sites_concept.md` (the spec).
2. Read this file: decisions §1, checklist §3, deviations §4, changelog §5, gaps §3.9.
3. Tests: `php vendor/bin/pest tests/Feature/PrivateSitesTest.php` (24 tests, green at last checkpoint).
   The suite runs on the dev sqlite DB **without auto-migrating** — after any change under
   `database/migrations/` run `php artisan migrate:fresh --force` again or tests hit the stale schema.
   Full Feature suite: `php -d upload_max_filesize=12M -d post_max_size=30M vendor/bin/pest tests/Feature` —
   without the ini override the app's preflight page ("upload_max_filesize too low") fails most HTML-content
   tests. With it, five pre-existing environment-dependent failures remain (`developed_sites` directory
   contents, `login_screen_can_be_rendered`, `users_can_authenticate`, GuestTest Sites, SiteVisitor redirect);
   they fail identically on the baseline commit — do not chase them as regressions.
   The `Integration` suite requires a live node + `tests_domain` env (unrelated to this work).
   Test isolation uses `uses(DatabaseTransactions::class)` on the dev sqlite DB — Mockery is not installed in
   vendor, so anything spawning artisan via `PendingCommand` (e.g. `RefreshDatabase`) crashes; avoid that trait.
4. **DB posture: fresh.** Private Sites ships on `migrate:fresh` (no back-compat migrations, no dual-read code).
   After touching migrations: `php artisan config:clear && php artisan cache:clear && php artisan migrate:fresh --force`.
5. `git stash -u` + many untracked files misbehaved once (pop restored untracked files but kept the stash,
   leaving tracked edits out of the worktree). Recovery: `git checkout stash@{0} -- <files>` for the
   `git diff HEAD..stash@{0}` file list. If files vanish unexpectedly, check `git stash list`.

Environment facts verified:
- PHP 8.5.4 CLI with native `ext-sodium` (XChaCha20-Poly1305 native; openssl AES-256-GCM fallback ladder in code anyway).
- `Compat::xwing_keygen()` → `[DecapsulationKey, EncapsulationKey]`; `Compat::xwing_encaps($ek)` →
  `['sharedKey','ciphertext']`; `Compat::xwing_decaps($dk, $ct)` → string. EK=1216B, CT=1120B, SS=32B.
- `Compat::mldsa65_sign(seed32, msg)` → Signature object (`->bytes()`); verify via `Compat::mldsa65_verify(vk, sig, msg)`.
  Malformed signature bytes **throw** `MLDSAInternalException` → all verifies wrapped (hardened
  `PQCryptoService::isCryptoCorrectVerKey`).
- `SiteConfigService::getSiteConfig(Site)` returns the merged config as an **object** (array access fails) and may
  return null before the first Site Definition is known — `MembershipService::configForSigning` covers that.
- The `visitors` table has **no `site_id`** column (and `password` is NOT NULL) — test helpers creating
  `Visitor` rows must set `password` and skip `site_id`.
- `config/database.php` ignores `DB_DATABASE=:memory:` for the default connection (uses
  `database_path('database.sqlite')`); the suite runs on the dev file DB inside transactions.
- CSRF `except` covers `p2p_api/*`; route limiter `snsec_handshake` (20/min) in RouteServiceProvider.
- `H::verKeyToHashedId(string $rawVkBytes)` takes **raw** bytes; handshake code base64-decodes before binding.

---

## 1. Architecture decisions (binding)

### Naming used in code
- SiteConfig key: `site_Is_Private` only (denormalized `sites.is_private`). `sites.snsec_local_member_id` =
  bootstrap identity hint. No roster/epoch/staleness config keys.
- Roster source: existing grant columns — `visitor_records.is_grant_record` + `grantee_visitor_id`
  (live rows only; soft-delete = revoked). Sentinel membership table constant:
  `MembershipService::MEMBERSHIP_TABLE = '_sn_membership'`.
- Settings: `announce_private_sites` only (default on). There is no `snsec_enabled` — SNSEC is unconditional.
- MessageTypes: **no new types** — membership grants replicate as ordinary `visitor_record` messages.
- Endpoints: `p2p_api/v2/snsec_handshake|snsec_resume|snsec_tunnel`; inner dispatch allowlist in
  `Consts::snsecTunnelEndpoints` (echo, receive_message_site_definition/site_peer/visitor_record/visitor_resource,
  receive_fulfilled_retrieval/crowd_query, request_data_endpoint, request_modified_between_dates,
  p2p_query_endpoint, p2p_visitor_files, resource_upload_endpoint, check_hashes_hosting_state,
  check_site_hosting_state/eagerness) — every entry has a matching `SnsecTunnelController` case and
  conversely.

### SNSEC handshake — static-ephemeral KEM (§6.3 of the concept)
```
A→B handshake_json { proto:'snsec-1', site_id, visitor_id, vk_b64, nonce_a_b64,
                     kem_pub_eph_b64, client_address, sig_a_b64 }
  transcript_A = snsec-1|site_id|visitor_a|nonce_a_b64|kem_pub_eph_b64   (ML-DSA-65 over transcript_A)
  B verifies: proto, size ≤64KB, site known+is_private+is_to_be_hosted (else uniform 403 not_member),
              vk↔id binding (H::verKeyToHashedId), sig_a, MembershipService::isAdmitted  ← THE gate
  B encapsulates ss to A's *ephemeral* EK (fresh X-Wing keypair per handshake — no static KEM keys anywhere)
  transcript_B = snsec-1|site_id|visitor_a|visitor_b|nonce_a|nonce_b|kem_ct|session_id
B→A { proto, session_id, visitor_id, vk_b64, nonce_b_b64, kem_ct_b64, sig_b_b64,
      ticket_id, ticket_ttl(900s), expires_in(3600s), transcript_b }
keys = HKDF-SHA256(ss, transcript_A||"\n"||transcript_B, ctx=site_id) → K_c2s/K_s2c (32B raw each)
Resume (no PQ): sig_a over transcript 'snsec-r|site|visitor_a|ticket_id|nonce_a'; responder re-checks
  isAdmitted; session re-keyed via HKDF(ticketKey, transcriptR); ticket PSK rotates per use
  (derive 'snsec-ticket-next-v1'); old ticket value vanishes with the rotation.
Tunnel: POST snsec_tunnel {snsec_packet = b64{sid,seq,ct}}; ct = AEAD(K_dir, pad(inner), aad);
  inner = {endpoint, site_id, ts, payload}; aad = 'snsec-1|sid|seq|dir|site_id';
  strict seq both directions, ±300s ts window, responses ALWAYS encrypted (StreamedResponse
  bodies captured via output buffering); padding buckets in Consts.
Session rows: `snsec_sessions` (responder: keys encrypt()'d at rest, per-site live cap 64, expiry sweep
  on handshake, ticket rotate; `ticket_issued_at` gives the ticket its own TTL independent of the
  1-hour session) and `snsec_peer_sessions` (requester, keyed peer+site, `responder_roster_bound`).
```
- `proto` string is carried for future negotiation only; no version-compat branches exist.
- Client-side gates (`SnsecClient`): responder identity binding (vk↔id, `visitor_id` from its own vk);
  `responderBindsToRoster(site, responderId)` — must be a roster member once our grant view is synced
  (`RosterStore::hasGrantKnowledge`), unbound pre-bootstrap; unbound sessions limited to
  `SnsecClient::BOOTSTRAP_ENDPOINTS = {request_modified_between_dates, request_data_endpoint, echo}`;
  `decodeTunnelResponse` refuses plaintext bodies, foreign sid, seq regressions; AEAD/seq failure
  drops the peer session and re-handshakes once.

### Roster & membership (concept §6.2)
- `RosterStore` is a pure view: `grants(site, withTombstones)`, `granteeIds`, `adminIds`
  (from `site_Admin_Signers`, split on `[ :;,]+`), `memberIds` = owner ∪ admins ∪ live grantees,
  `isMember`, `hasGrantKnowledge` (any grant row replicated — the bootstrap signal),
  `rosterEntries` (admin view: granted/revoked/admin/owner state per identity).
- `MembershipService::isAdmitted(site_id, visitor_id)` — fail-closed on: invalid ids, no usable AEAD,
  unknown or public site; else `RosterStore::isMember`. One API, every gate.
- Enrollment/revocation helpers (admin panel + CLI reuse them):
  `publishMembershipGrant(site, signer, grantee, table=_sn_membership)` — signer must pass
  `PermissionService::isSiteAdmin`; builds the grant record (`_sn_is_grant_record`, `_sn_grantee_visitor_id`,
  entity `<createdMicro>_<signerId>`), signs with the signer's seed, stores the local `visitor_record` row
  (soft-delete aware, never into the site SQLite) and enqueues `visitor_record` gossip (priority 20) + audit.
  `revokeMembership(site, signer, member)` — re-signs each live grant row as its **newer deleted version**
  (`_sn_entity_updated/_sn_entity_deleted = now`, row soft-deleted locally) and gossips each tombstone.
  Non-admin signers rejected; invalid grantee ids rejected.
- Integrity: grants keep the existing admin gate + record-consistency rules; nothing MR-specific exists.
- Identity presentation (`SnsecIdentityResolver`): owner seed (vk must re-derive `site_id`) → local
  `Visitor` with seed ∩ `RosterStore::memberIds` → `snsec_local_member_id` hint **only while no grants are
  known**. The responder-side roster check stays the boundary: the hint lets a node *ask*, never be admitted.

### Enforcement (concept §6.4 → `SnsecGuard` + `SnsecAdmitted` + guards)
- v1 refusals (403 `snsec_required`, audit `v1_private_site_refusal` + reputation −5): `receive_message_*`
  (guard checks the wrapper site **and** the site declared inside the record payload —
  `SnsecGuard::innerSiteId` closes null-wrapper bypass), `request_data_endpoint` (also 403 when the
  requested chunk row is tagged to a private site — anti-fishing, **plaintext probes only**: admitted
  tunnel requests pass), `request_modified_between_dates`, `p2p_query_endpoint`, `p2p_visitor_files`,
  `resource_upload_endpoint`, `receive_fulfilled_retrieval`, `receive_fulfilled_crowd_query` (guarded
  via the local CrowdQuery row). Uniform 404 `not_found`: `check_hashes_hosting_state`,
  `check_site_hosting_state/eagerness`. All bypassed only via `snsec_admitted` (set by middleware /
  internal tunnel dispatch).
- `is_private` is a **derived** flag: `P2pReplicationService::refreshIsPrivateFlag(site)` recomputes it
  from the NEWEST Site Definition version (`orderByDesc entity_created`) after every definition ingest —
  out-of-order delivery or replay of an older public version cannot flip enforcement off. Bootstrap
  Site rows (definition replicated, site not added locally) are created with `is_to_be_hosted = 0`:
  replicating a definition never auto-enables hosting.
- `SnsecAdmitted` middleware: packet/session/seq/ts/endpoint/site checks, **roster re-check per request**
  (revocation kills live sessions on next request: session deleted + audit), payload site forced to the
  session's site, single session save per packet, responses always encrypted with a size cap
  (`snsecTunnelMaxBytes` exceeded → `response_too_large` refusal instead of unbounded buffering —
  full streaming AEAD framing is a §3.9 gap).
- Deny vocabulary: `deny()` emits the classification in BOTH `reason` and `snsec_error`
  (`replay`, `aead_failure`, `bad_packet`, `undecodable`, `malformed_inner`, `ts_window`,
  `endpoint_not_allowed`, `site_mismatch`, `payload_site_mismatch`, `not_member`,
  `response_too_large`, `session_expired`); `SnsecClient::httpPost` parses `snsec_error` first so the
  retry/self-heal whitelist actually matches.
- `SnsecTunnelController` dispatch → existing handlers; upload/hash-check justification must belong to
  the session site; `receive_message` envelope site must equal the session site (and the inner record
  site is checked too — missing site declaration is rejected, not passed). Tunnel cases
  `receive_fulfilled_retrieval` / `receive_fulfilled_crowd_query` relay member data.
- Outbound routing (`isPrivateSite ? SnsecClient : v1`): `PeerTransport::post` — the shared decision
  used by the publish-fanout probes (`check_hashes_hosting_state` ×2, `check_site_hosting_eagerness` in
  `isPeerEagerHostingSite`) and `BackgroundProcessingController::verifySitePeer`
  (`check_site_hosting_state`) — plus inline `ClientController::handleCrowdRetrievalOrder`
  (site definitions + chunks), `QueryController::handleCrowdQueryOrder` (query + visitor-files variants;
  internal fulfilled-relay dispatch sets `snsec_admitted` for private sites),
  `ReplicationController::feedRequestWithTransport`, `BackgroundProcessingController::sendMessageToPeer`
  (private gossip always tunnel; refusal stays refusal — no downgrade path) and
  `PassiveClientController::responseToActivesAction` (private fulfilled results/retrievals travel the
  tunnel; internal local serving marks `snsec_admitted`).
- PeerMix: private sites → member-verified SitePeers first (`member_verified_at`, recency), tracker
  candidates appended, still admission-gated on arrival; trusted-Site-Peer quorum shortcut disabled for
  private sites (a non-member trusted host must not shortcut freshness).
- `announce_private_sites=false` short-circuits tracker announce/scrape for private sites (link discretion).
- IPFS: `ChunkService::saveChunkAndHash` skips publish when `SnsecGuard::isPrivateSite($siteId)`; publish
  flow passes `site_id` and skips the file-blob publish for private sites; **visitor uploads**
  (`BackendController::uploadVisitorFile`, incl. the API-token variant) chunkify with the site context,
  gate the whole-file publish and tag the row; private rows keep `ipfs_hash = NULL`; joined whole-file
  rows inherit a private tag from their chunks; tunnel-fulfilled retrieval rows tag from the retrieval
  row; `cached_resources.site_id` comes from the signature-verified justification envelope
  (`SiteDefinitionEnvelope->site_id` / `VisitorRecordEnvelope->site_id`, parsed from record_json).

### Console (concept §7.4)
- `sn:gen-identity [--out=file]` — seed + visitor_id + vk JSON, offline, no network.
- `sn:manage-roster {site} list|enroll|revoke --member= --table= --signer=` — admin CLI over the
  grant helpers; refuses without usable AEAD; `list` renders `RosterStore::rosterEntries`.
- `sn:set-member-identity {site} {visitor}` — stores the `sites.snsec_local_member_id` bootstrap hint.

### Admin UI (concept §7.4)
"Private Sites" is a **navbar dropdown** (`admin_menu.blade.php`) with three items, each a distinct page
(`PrivateSitesAdminController`, auth_admin):
- **Private Site Membership** — `admin/private_sites/membership` (GET) + `membership` (POST → `membershipAssign`).
  The UI equivalent of `sn:set-member-identity`: pick a **known site** from a dropdown, or supply a
  `site_id` + `create_shell=1` to first create a shell Site exactly like a first browser visit would
  (`is_published=true`, `is_to_be_hosted` when dev node), then set `snsec_local_member_id` (the local member
  identity) and `is_private=true`. Validates the visitor holds a local `encrypted_seed`. Reports the bootstrap
  hint vs synced-grant membership state; lists current `snsec_local_member_id` assignments. View:
  `admin_private_membership.blade.php`.
- **Private Sites Ownership** — `admin/private_sites/ownership` (was `admin/private_sites/index`): per-private-site
  roster table (live/revoked/owner/admin states + grant tables), enroll (visitor_id + optional table, defaults
  `_sn_membership` sentinel), revoke (tombstones live grants) with the **admin-facing tombstone-semantics**
  explanation, and the identity-download invite. Links out to the dedicated Audit Log filtered to the site.
  View: `admin_private_sites.blade.php`.
- **Audit Log** — `admin/private_audit`, a `livewire-powergrid` table (`PrivateSitesAuditTable`,
  `tableName='private_sites_audit'`) over `audit_log`: searchable columns (site/event/visitor/address/details),
  filters (event, site_id, created_at datetimepicker), per-row checkbox + header buttons **🔄 reload**,
  **🗑 bulk-delete** and **🧹 clear-all** (site-scoped when opened via a site), plus the shared
  `<livewire:auto-refresh tableName="private_sites_audit">` 3s autoreload — matching the other grids. Optional
  `?site_id=` pre-filter. View: `private_audit.blade.php`.
- `resources/views/developed_sites.blade.php`: `private_site` checkbox only. Publishing private refuses when
  AEAD is unusable; sets config flag + `sites.is_private`; **does not** touch
  `site_Requires_Authentication`, staleness or genesis state (there is none).

## 2. Phase mapping (concept §9)

P1 ✅ · P2 (UX polish: roster diff, last-seen aggregation, browser gateway) — pending, §3.9.

## 3. Checklist

### 3.1 Crypto core
- [x] `PQCryptoService` ephemeral X-Wing ops (`kemEncapsulateTo/kemDecapsulate`) + hardened `isCryptoCorrectVerKey`
- [x] `SNSEC\Aead` (sodium→openssl ladder, nonce-prefixed seal, open null on failure)
- [x] `SNSEC\KeySchedule` (HKDF-SHA256 session/ticket derivation, transcript builder)
- [x] `SNSEC\SnsecWire` (packet encode/decode, AAD, padding), `SNSEC\SnsecException`

### 3.2 Migrations (`2026_10_20_0000xx_*`, fresh — edited in place, no ALTER-history; guarded with
      `hasTable`/`hasColumn`/`hasIndex` so re-runs and old dev DBs don't hard-fail)
- [x] `000002_create_snsec_session_tables` — `snsec_sessions` (ticket/key columns encrypt()'d at rest,
      `ticket_issued_at`; write-only columns dropped), `snsec_peer_sessions` (`responder_roster_bound`,
      `ticket_issued_at`, unique peer+site)
- [x] `000003_create_audit_log_table` — `audit_log` (pruned by age + row cap — `AuditService::prune`)
- [x] `000004_add_private_sites_columns` — sites(`is_private`, `snsec_local_member_id`),
      site_peers(`member_visitor_id`, `member_verified_at`, index site+verified), cached_resources(`site_id`),
      visitor_records grant-roster index (`site_id`, `is_grant_record`, `grantee_visitor_id`),
      content_retrievals(`retrieval_id`) index

### 3.3 Membership & admission
- [x] RosterStore (grants view); MembershipService (`isAdmitted`, grant publish/revoke helpers, signer helpers)
- [x] SnsecIdentityResolver (owner ∪ roster ∪ bootstrap hint); ingest wiring (grants ride existing
      visitor_record admin gate; exclusion from site SQLite already exists for grants)
- [x] `SiteConfig` key `site_Is_Private` (defaults false / example true)

### 3.4 SNSEC
- [x] SnsecController handshake/resume (uniform fail responses, session caps, member-peer marking,
      ticket issuance-time TTL);
      SnsecAdmitted middleware (seq/ts/endpoint/roster/replay, classified deny vocabulary, single session
      save per packet, response encryption incl. buffered+size-capped streams);
      routes v2 + `snsec_admitted` alias + `snsec_handshake` limiter
- [x] SnsecTunnelController dispatch (all allowed endpoints, session-site + inner-site binding,
      justification checks, fulfilled-relay cases)
- [x] SnsecClient (handshake/resume state machine, `rosterEvaluable`-gated bootstrap restriction with
      non-sticky binding, transcript re-derivation, ticket TTL, plaintext-response refusal);
      outbound retrofits (gossip send, crowd query + relay, retrieval + relay, replication feed, upload
      flow, passive fulfilled relay) + `PeerTransport::post` for the probe/verify callers
- [x] Consts protocol facts + padding buckets + tunnel allowlist

### 3.5 Data plane boundaries
- [x] Chunk/site tagging: `cached_resources.site_id` set on publish, visitor uploads (incl. API-token
      variant), tunnel upload ingest (envelope-declared site), fulfilled-retrieval saves and join paths
- [x] IPFS never published for private-site content (chunk save, publish flow, visitor upload, join rows)
- [x] v1 `request_data` anti-fishing refusal via site-tagged rows
- [x] No per-record at-rest crypto anywhere (plaintext by design — concept §6.5/Q6)

### 3.6 Topology
- [x] SitePeer member linkage on successful handshake **from both sides**: responder via
      `SnsecController::markMemberPeer`, requester via `SnsecClient` (handshake + bound-resume refresh)
      — shared `SitePeer::noteMemberVerified` primitive (`member_visitor_id`, `member_verified_at`)
- [x] PeerMix member-preference; announce toggle; trusted-peer quorum gate for private sites

### 3.7 UX/provisioning
- [x] gen-identity / manage-roster / set-member-identity commands
- [x] publish private flag (AEAD gate, is_private denormalization, IPFS skip, site-tagged chunks)
- [x] setting `announce_private_sites` + admin panel (roster/enroll/revoke/invite/audit + tombstone docs)
      + **nav link** (`admin_menu` "Private Sites")
- [x] audit retention (`AuditService::prune` wired into `purgeExcessiveRecords`) + reputation hits
      resolved by IP as well as URL (`AuditService::hitReputation`)

### 3.8 Testing
- [x] `tests/Feature/PrivateSitesTest.php` — **24 tests / 125 assertions**, `DatabaseTransactions`:
      membership UI (pages render, assign hint+private on known site, shell creation for unknown
      site, seedless-visitor rejection, Sites-admin grid shows Private column),
      bidirectional `SitePeer::noteMemberVerified` marking (new/existing/self cases + mix query),
      AEAD seal/open/tamper; KeySchedule determinism/site-binding/transcript separation; ephemeral X-Wing
      roundtrip + non-determinism + wrong-key; roster-from-grants (live/tombstoned/owner/admins, memberIds);
      grant tombstone revocation incl. gossip enqueue; admin gating + sentinel-grant carries **no** table write
      rights (`hasSignerRightsToTable` false) yet admits; fail-closed `isAdmitted`; invalid grantee ids;
      **`is_private` follows the newest definition, not the last-ingested one**; handshake: member ok +
      session/peer markers, stranger refusal, unknown-site **identical** refusal, tampered sig, spoofed-id
      re-signed transcript; resume happy path + ticket rotation + **ticket-issuance TTL refusal** +
      revocation refusal; tunnel echo roundtrip, replay (classified `reason`), ts-window,
      revocation-mid-session (session deleted); foreign-site payloads (transport 403 `site_mismatch` +
      controller `site_mismatch` for gossiped messages); plaintext tunnel response rejection vs valid
      packet (`decodeTunnelResponse`); **local client handshake construction smoke** (keygen→transcript→sign
      path runs without fatal before transport); roster binding evaluation incl. **all-revoked fail-closed** and
      **unbound bootstrap restriction**; envelope DTO site_id extraction; v1 refusal matrix (403/404 +
      public-site control); private chunk anti-fishing 403; IPFS skip + tagging (private NULL vs public
      tagged); audit rows for v1 refusal + not-member.
- [x] Full Feature suite at parity with baseline (§0.3: same 5 env-dependent failures)
- [x] `php -l` clean on every changed/new file

### 3.9 Remaining / known gaps (next iteration candidates, in priority order)
- [ ] Tunnel responses are buffered to a single AEAD blob (size-capped refusal beyond
      `snsecTunnelMaxBytes`); proper fix is segmented streaming frames (own seq per frame) so large
      feeds/queries stay streamable on low-memory hosts.
- [ ] Passive action-order stream (`passive_trigger_new_action_order`/`passive_fetch_queued`) stays v1; private-site
      orders are enforced at *execution* endpoints, but the order-issuing channel itself rides plaintext
      (concept D4 in §4) — order payloads carry no content, only references.
- [ ] Live two-node HTTP end-to-end (two clients) integration test — Integration suite needs `tests_domain`.
- [ ] `sn:resources-maintenance` is not private-site aware (reconcile/tagging for rows with `site_id` set) — low risk
      since plaintext is the storage posture, but confirm it never re-publishes private rows to IPFS.
- [ ] Roster "last seen" aggregation across site_peers in the panel; audit export.
- [ ] Browser gateway for enrolled members' guests (concept R7 — deferred by design).
- [ ] Optional DHT source when it lands (candidate feed only; no protocol change expected).
- [ ] If forward secrecy from membership changes is ever demanded: that is a protocol-level reconsideration
      (MLS-style), out of scope for this design — do not bolt epochs back on.

## 4. Deviations log

| # | Concept | What we did | Why |
|---|---|---|---|
| D1 | §6.3 handshake responder-encrypted to a member key | static-ephemeral: responder encapsulates to the requester's fresh ephemeral EK | Requester can't know responder KEM keys before first contact; no member ever holds static encryption keys — there is nothing to distribute, certify or rotate. Identity binding via sig_A/sig_B over transcripts unchanged. |
| D2 | dedicated membership records | roster *is* the grant ledger (`is_grant_record` + grantee), sentinel table `_sn_membership` for membership-only grants | Reuses feeds/queues/dedup/LWW/admin-gating verbatim; zero new record or message types; grant revocation semantics already documented for site admins. |
| D3 | §6.2 pre-sync bootstrap allowance | unbound requester sessions restricted to `BOOTSTRAP_ENDPOINTS`; "unknowable" = no Site Definition *and* no grant records (incl. tombstones) replicated; binding stored per peer session, recomputed on every resume, never sticky | Cold members cannot evaluate the responder's membership before site/grant state syncs; signature verification still gates everything they pull; once state exists the roster check fail-closes on every handshake/resume. |
| D4 | §6.3 passive streams inside SNSEC | passive session endpoints remain v1; enforcement at execution endpoints | See §3.9 — orders can only *cause* data-plane calls, which are gated. |
| D5 | trusted-peer quorum | shortcut disabled for private sites | A non-member trusted host could otherwise short-circuit freshness. |
| D6 | §6.5 chunk boundary | shared plaintext chunk pool with first-creator `site_id` tagging | Plaintext by design; a chunk legitimately public stays public (Q7); existing rows are never re-tagged to private (that would break public-site serving for shared content). |

## 5. Changelog (append newest on top, one entry per phase)

- **2026-12-04 (UI expansion + test merge)** Replaced the working tree with the merged fork
  (`Private-Sites` @ remote, keeping vendor/.env/storage) and layered the admin UX on it: "Private Sites"
  became a navbar dropdown — **Private Site Membership** (`/admin/private_sites/membership` UI twin of
  `sn:set-member-identity`, incl. visit-like shell-site creation from `site_id`+`visitor_id`), **Private
  Sites Ownership** (former panel, inline audit table removed) and **Audit Log** as a dedicated
  `livewire-powergrid` table (`PrivateSitesAuditTable`: reload/bulk-delete/clear-all + shared autoreload,
  optional `?site_id=` filter). `SitesAdminTable` gained a sortable **Private** column (✓/empty, after
  "Is to be hosted"). `tests/Feature/PrivateSitesTest.php` merged with remote commit `5a71ff4`
  ("Additional tests": member-verified marking + local handshake smoke) as a common superset — remote file
  taken as base, membership-UI test appended → **24 tests / 125 assertions green**; Feature suite delta vs
  remote is test-additions only.

- **2026-12-03 (design-flaw fix)** Requester-side member marking was missing (only the responder's
  `markMemberPeer` wrote `member_verified_at`), leaving `getMemberPreferringPeerMix` permanently empty
  for dial-only/new-member nodes — the concept's "prefers its last handshake-verified peers" promise
  (§6.6/Q2) was unimplementable and bootstrap wasted PQ handshakes on unverified tracker candidates.
  Fix: shared `SitePeer::noteMemberVerified` primitive (self-address guard, source-preserving upsert,
  archive revival) called from `SnsecController::markMemberPeer` (delegated) and from `SnsecClient`
  after roster-bound handshake + on resume; concept Q9 rewritten (bidirectional logic, bootstrap seed,
  corrected resume paragraph); new test (23/112 green).
- **2026-11-27 (review pass)** `/review uncommitted` (6-track sub-agent review) → all findings fixed:
  (1) bootstrap binding made real — `responder_roster_bound` can be false, `rosterEvaluable` gates it,
  resume recomputes (was never-sticky-dead code allowing full tunnel to unverified responders);
  (2) `is_private` re-derived from the NEWEST definition (`refreshIsPrivateFlag`) — stale/replayed older
  definitions no longer flip enforcement off, bootstrap rows get `is_to_be_hosted=0`;
  (3) `chunkIsPrivate` now plaintext-only — admitted tunnel members can retrieve private chunks again;
  (4) visitor-file uploads gated on IPFS + site-tagged (and `chunkify` site passed through);
  (5) passive `responseToActivesAction` + fulfilled-receiver guards: private results travel the tunnel,
  `receive_fulfilled_*` added to the tunnel allowlist; (6) tracked per-site sqlite deletion reverted,
  `storage/logs` untracked + ignored. Plus: inner-site checks in gossip guards (`SnsecGuard::innerSiteId`),
  classified deny vocabulary wired to the client retry whitelist, `PeerTransport` made the real outbound
  entry for probes/verify (fixing dead private-site genesis verification), ticket `ticket_issued_at` TTL,
  transcript re-derivation on the client, envelope `site_id` extraction (+ retrieval/upload tagging),
  admission/roster indexes, response size cap, audit pruning + IP-fallback reputation hits, admin nav
  link, dead code removed (PeerTransport replaced not deleted — now used; `mustNotPublishToIpfs`,
  `constantTimeEquals`, `resetMethodCache`, `hashTranscript`, `SnsecSession::ticketKey`, `scopeForSite`,
  write-only columns/attributes/params, `SnsecException::$httpStatus`). Suite: 21 tests / 100 assertions.
- **2026-11-27** P1 completed and verified: Lite protocol finalized (no epochs/SCK/IPBs/rotation/capability
  negotiation), grants-derived roster end-to-end (helpers, panel, CLI), SNSEC handshake/resume/tunnel with
  bootstrap restriction + binding gates + always-encrypted responses, v1 refusal matrix, outbound tunnel
  routing ×5, IPFS/publish chunk tagging + non-publication, anti-fishing refusal, PeerMix member preference +
  quorum gate + announce toggle, migrations consolidated for fresh installs, dev DB rebuilt
  (`migrate:fresh`), caches cleared, `PrivateSitesTest` rewritten as the Lite suite (18/94 green), Feature
  suite verified at baseline parity (stash-cycle recovered via `git checkout stash@{0} -- …`), concept and
  progress docs rewritten as the design of record.
- **2026-11-20** Initial P1 code written on the `private-sites` branch (crypto core, services, SNSEC, guards,
  wiring, admin surface) and reviewed against the concept.

## 6. Verification log

- `php vendor/bin/pest tests/Feature/PrivateSitesTest.php` → **24 passed (125 assertions)** at this checkpoint.
- `php -d upload_max_filesize=12M -d post_max_size=30M vendor/bin/pest tests/Feature` → 26 passed / 5 failed —
  identical to the baseline failure set (§0.3); no regressions attributable to this work.
- `php artisan migrate:fresh --force` on `database/database.sqlite` → clean (after the guarded-migration +
  index rewrite); `route:clear`/`config:clear`/`cache:clear` run.
- `php -l` clean on every changed/new file; grep sweep shows no references to removed subsystems
  (epoch, SCK, RecordCrypto, ChunkCrypto, IPB, member_record, capability fields, dropped settings) and
  none to the review-pass dead code.
- Not yet exercised: live two-node HTTP end-to-end (needs running client instances; Integration suite prerequisites).

## 7. Doc pointer

Per the concept's note: this file lives next to `private_sites_concept.md` as the implementation progress log;
update §3/§4/§5 (and §0 gotchas) as you go.
