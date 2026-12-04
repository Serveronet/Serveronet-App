# Private Sites on Serveronet — Concept Document

**Status:** Design of record · **Audience:** Serveronet client architects and implementers
**Scope:** High-level design of *members-only* (private) Sites on top of the current Serveronet Client technology.

---

## 1. Executive Summary

Serveronet Sites today are public by design: site definitions, visitor records, files and database queries replicate and respond over a P2P plane that is **authenticated by nobody and encrypted by nothing** — only *signed* (ML-DSA-65). Any peer that learns a Site ID can query its records, download its chunks and inject gossip messages.

**Private Sites** change the network posture, not the site technology. A private Site belongs to a closed set of **members**. For such a Site:

- **Membership is the roster, and the roster is the grants.** A member of a private Site is any identity that holds a **live grant record** on that Site, plus the site owner and the `site_Admin_Signers` implicitly. There is no separate membership subsystem: enrolling a member means an admin publishing a grant record, revoking means publishing its newer, deleted (tombstoned) version. The roster is therefore *dynamic by construction* — it is a view over data that already replicates, already has LWW conflict resolution and already has admin-gated write policy.
- **Exchange is restricted to member nodes.** Site assets and visitor data replicate and answer queries only between clients presenting a member identity, over **SNSEC** — a mutually authenticated, post-quantum, application-layer encrypted channel.
- **Non-members are rejected.** Messages, queries, retrieval requests, uploads and replication feeds from non-member identities or nodes are refused at every peer-facing endpoint, with audit trail. **Becoming a non-member blocks receiving further updates**: every admission decision is evaluated against the *current* roster state at the moment of the request — there are no time-based keys, epochs or group re-keys to invalidate.
- **Discovery stays public and decentralized.** Private Sites announce on the same public trackers as any Site (and, later, through the planned DHT). What an observer can learn is *which nodes may host a Site*, never *what the Site contains*: every byte behind those addresses is roster-gated and transport-encrypted. No infrastructure anchor is required after genesis — the owner super-seeds the Site once, then may go passive or offline.
- **Everything is encrypted in transit at the application layer.** SNSEC wraps all private-site peer-to-peer traffic, so confidentiality holds even over plain HTTP, hostile proxies, and MITM positions. HTTPS/TLS is treated as opportunistic noise-canceling, never as a security assumption.
- **Sites keep working exactly as before.** The Site API, envelopes, grant records, replication sessions, crowd queries, chunk store and IPFS integration are reused unchanged. No visitor authentication is forced, no separate storage quota applies — a private Site behaves like a regular site everywhere a member's own client is concerned. Enforcement lives inside the Client; site authors change nothing but a checkbox.

The design adds two primitives to the existing stack and one policy layer:

| New primitive | Built on / replaces |
|---|---|
| **SNSEC** — mutually authenticated, quantum-resistant peer channel (X-Wing / ML-KEM-768 + X25519 → XChaCha20-Poly1305) | New transport layer for all `p2p_api` traffic of private Sites; replaces `verify => false` as the security anchor |
| **Roster = grants** — membership evaluated from existing grant records (`_sn_is_grant_record`, `_sn_grantee_visitor_id`) plus owner/admins | Reuses the existing Grant-Record mechanism as the single source of membership truth |
| **Admission policy layer** — `MembershipService::isAdmitted()` at every peer-facing gate, fail-closed | New middleware + guards over the existing endpoints |

There is deliberately **no** Site Content Key, **no** membership epochs, **no** key rotation machinery and **no** encryption-at-rest of replicated rows or cached chunks. Confidentiality comes from the channel and the gate, and from treating an enrolled member's own machine as a trusted endpoint (see §5, §11 Q6 for the residual-risk stance).

---

## 2. Problem Statement and Goals

### 2.1 Problem

Serveronet's replication model assumes "public data to the world": whoever asks and holds valid justification gets data. Organizations and communities need Sites whose **assets and visitor data are visible only to a controlled membership**, with:

- identities created outside Serveronet (corporate IdP, offline key ceremony, imported seeds);
- membership that **changes over time** (adds and removals by the site admin);
- **no reliance on HTTPS** — many peers run plain HTTP on port 15080, behind NAT, proxies and Tor;
- protection against **network-level observers and man-in-the-middle attackers**, now and against future quantum adversaries.

### 2.2 Goals

1. **G1 — Membership-only exchange:** site data assets (files, chunks, site definitions) and visitor data (records, query results) are exchanged exclusively between member nodes of that Site.
2. **G2 — Reject non-members:** messages, gossip, queries, uploads, replication feeds and file retrievals from non-member identities/nodes are rejected deterministically, with audit trail. Losing membership blocks all *further* updates.
3. **G3 — Encryption in transit, always:** all P2P payloads of a private Site are confidential and integrity-protected at the application layer, independent of TLS.
4. **G4 — Post-quantum cryptography preferred:** PQ KEM + PQ signatures as primary; classical primitives only as hybrid insurance.
5. **G5 — Dynamic roster, zero extra state:** the member set follows the site's grant records automatically; add/remove is an ordinary signed record flowing through ordinary replication.
6. **G6 — Same site experience:** existing Site API semantics, SPA support, databases, grants, replication UX work unchanged for private Sites — including visitor authentication policy and size limits, which behave exactly as for regular sites. A site flag, not a rewrite, makes a Site private.
7. **G7 — No plaintext leaves the membership boundary:** IPFS and any shared publishing never receive private-site bytes; every wire copy is SNSEC-encrypted.
8. **G8 — Decentralized discovery, no infrastructure anchors:** private Sites use the existing public discovery plane (trackers today, DHT when planned) exactly like public ones; after super-seeded genesis, *no permanently online privileged node — including the site owner — is required* for any function of the system.

### 2.3 Non-goals

- Anonymity of the membership list from other members (members hold the grants, hence the roster, by necessity).
- Protecting a member node's *local* site data from the node's own operator or a compromised host (endpoint compromise is out of scope).
- **Forward secrecy from membership changes.** Losing membership guarantees no *further* updates; bytes already replicated to a former member's disk are not crypto-recallable. This is an accepted, documented boundary (§5, Q6) in exchange for removing the epoch/rotation machinery.
- Replacing HTTPS deployments; SNSEC complements TLS where present.
- Restricting which *members* may write beyond what grant records already express (grants double as membership by design; a membership-only grant can be issued on the `_sn_membership` sentinel table which names no real site table).
- Blockchain/token features of any kind.
- **Hiding site existence or the announcing host set from observers** — discovery metadata is public by design (G8). Privacy applies to content and exchange, never to topology.

---

## 3. Background — Current Serveronet Technology (relevant base)

Condensed from `resources/documentation/` and the client codebase:

- **Identities:** every identity (Site Owner, Site, Visitor) is a 32-byte seed deterministically expanded to an **ML-DSA-65** (FIPS 204, Dilithium-class) keypair via `paragonie/pqcrypto_compat`. IDs are `base32(sha256(verification_key))`, 52 chars (`app/Http/H.php`), used as `site_id`, `visitor_id`, and Site subdomains (`<site_id>.snet.localhost:15080`).
- **Envelopes:** data replicates as `{record_json, signature, signer_verification_key_base64}`. Receiving peers verify (1) the ML-DSA signature, (2) vk↔ID binding, (3) policy (`PermissionService`: owner / `site_Admin_Signers` / grant records). **Grants** are ordinary signed records with `_sn_is_grant_record` + `_sn_grantee_visitor_id`: an admin publishes a grant to give a visitor rights on a named table; revoking means marking that record deleted (a newer, tombstoned version; LWW settles which node's copy wins). Grants never enter the per-site SQLite DB; they live in the master `visitor_records` table.
- **Discovery:** BitTorrent-style announce with `info_hash = sha1(site_id)` to public trackers + gossiped `SitePeer` records + client-local built-in tracker. Peer = `client_address` URL (`http(s)://host:port/`), optionally `.onion`. No cryptographic peer identity, no authentication on any `p2p_api/v1/*` endpoint (rate limiting only), Guzzle with `verify => false` — TLS is opportunistic.
- **Replication:** gossip queue (`p2p_messages` → `receive_message_endpoint_*`), catch-up feeds (`request_modified_between_dates` → replication sessions), crowd queries with quorum (`p2p_query_endpoint`), pull retrieval of chunks (`request_data_endpoint`), uploads with signed justification (`resource_upload_endpoint`), IPFS as secondary CDN, SHA-256 content-addressed chunk store (`storage/app/cached_resources`). Per-site SQLite DBs hold queryable record state.
- **Serving:** browsers hit any client; files stream from the chunk cache; `site_Requires_Authentication` gates visitor interaction per site config.
- **NAT traversal:** passive peers hold long-poll "action order" streams against active peers.
- **Crypto availability:** the vendored compat library **already ships ML-KEM-768 and X-Wing** (hybrid X25519 + ML-KEM-768, draft-KEM). PHP's libsodium provides XChaCha20-Poly1305 AEAD and HKDF-SHA256 natively.

**The gap:** signing ≠ membership, and there is **no confidentiality, no peer authentication, and no data-exclusion mechanism** anywhere on the P2P plane. Private Sites must add exactly these — and the grants mechanism is already a signed, replicated, admin-gated membership list waiting to be read as one.

---

## 4. Concepts and Terminology

| Term | Definition |
|---|---|
| **Private Site** | A Site whose Site Config sets `site_Is_Private = true` (denormalized to `sites.is_private`). All P2P exchange for it is restricted to its member set. |
| **Member (identity)** | A Serveronet-format identity (`visitor_id` + ML-DSA-65 vk) that holds a live grant record on the Site, or is the owner / a `site_Admin_Signers` member. Identities are provisioned outside Serveronet (`sn:gen-identity`); only the `visitor_id` is shared with the admin. |
| **Roster** | The dynamic member set evaluated from the Site's grant records (live grants ∪ owner ∪ admins). Not a stored object: a view (`RosterStore`) over `visitor_records` that replication keeps fresh. |
| **Membership grant** | An ordinary grant record published by an owner/admin, by default on the sentinel table `_sn_membership` (which matches no real site table, so it grants membership without write rights). Enrolling = publishing one; revoking = publishing the newer deleted version. |
| **SNSEC** | Serveronet Secure Channel: an application-layer, mutually authenticated, PQ key-established AEAD transport used for all peer-to-peer HTTP of private Sites. |
| **Admission** | `MembershipService::isAdmitted(site_id, visitor_id)` — the single fail-closed predicate asked at every gate. |
| **Bootstrap session** | A client-side SNSEC session whose responder identity is not yet verifiable against the local roster (no grant records replicated yet). Allowed, but restricted to membership-repair endpoints. |

---

## 5. Threat Model

| Adversary | Capability | Mitigated by |
|---|---|---|
| **Network observer** (ISP, passive tapping) | Sees all plaintext HTTP today: records, queries, files, who hosts what | SNSEC encrypts every private-site exchange; payloads padded to fixed buckets |
| **MITM** (on-path attacker: hostile proxy, rogue network, BGP) | Today: reads and *injects* arbitrary traffic; TLS optional and `verify => false` | SNSEC transcript binding to member verification keys, AEAD integrity, strict sequence numbers, timestamp windows. A MITM without a member seed cannot impersonate or mutate; plaintext of a private Site is never served to it |
| **Non-member peer** (legitimate SN node, not in roster) | Full protocol knowledge; can call any endpoint | Admission check on every peer-facing surface: handshake-authenticated `visitor_id` must be in the *current* roster (live re-check on every tunnel request); v1 endpoints refuse private-site traffic outright; gossip from non-members never reaches a member's ingest |
| **Former member** (revoked) | Knows old keys, old peers, old addresses; *retains the plaintext data already on its disk* | Tombstoned grant → the current roster excludes it → `403 not_member` at handshake and per-request, immediately on every node that has replicated the tombstone; it receives **no further updates**. Recall of bytes it already holds is out of scope (endpoint compromise boundary) — local purge follows the normal storage-management rules |
| **Curious insider member** | Reads everything (necessary capability) | Out of scope by definition; auditable. Fine-grained write control remains with Grant Records |
| **Discovery-layer observer** (tracker operator, announce scraper, future DHT crawler) | Learns that a Site exists and which nodes announce as hosts | **Accepted and designed-for** (G8): announces carry no content; discovered addresses are *candidates, not credentials* — every data plane behind them refuses non-members. Per-node link discretion remains available (Tor/onion, passive mode, `announce_private_sites=false`) |
| **Compromised transport deployment** (HTTP-only port 15080, hostile shared hosting) | Full read/write of wire | SNSEC is deployment-independent — it does not assume TLS, ports, or network honesty |

Not in scope: endpoint compromise of a member's machine, physical access, coercion, traffic analysis of *who talks to whom* (mitigated opportunistically by Tor/onion and padding, not guaranteed).

---

## 6. Architecture

### 6.1 Identity — nothing to add

Private Sites reuse the existing identity exactly as it is: the ML-DSA-65 seed yields the verification key and `visitor_id = base32(sha256(vk))`. A handshake proves possession of the seed by signing the channel transcript; the vk is self-certifying against the `visitor_id` binding both peers already verify. **No key bundles, no separate encryption keypair, no certificate chain**: the requester contributes a fresh, ephemeral X-Wing keypair per handshake (§6.3), so members never need to publish or keep a static KEM key. A member's public half is just their `visitor_id`.

### 6.2 Membership — the roster is the grants

The roster is data that already exists. Every hosting client evaluates, identically:

```
member(site) = { site_id }                       — the owner identity
             ∪ site_Admin_Signers                — from the signed Site Definition config
             ∪ { grantee_visitor_id : live grant record on this site }
```

A grant is *live* iff its `visitor_records` row is not tombstoned (soft-deleted), which the existing LWW ingest already guarantees: whichever node holds the newer version of the record — live or deleted — reads membership the same way.

- **Provisioning outside SN:** `artisan sn:gen-identity` (on the member's own machine, or any client) produces `{seed, visitor_id, vk}`. The seed stays with the member; the `visitor_id` goes to the site admin. Nothing else is exchanged.
- **Enrollment (add):** an owner/admin publishes a grant record for that `visitor_id` — from the admin panel, `sn:manage-roster … enroll`, or any regular grant flow. `MembershipService::publishMembershipGrant` signs it with the admin's seed, stores it locally (never into the site DB, like all grants) and gossips it as a normal `visitor_record`. It replicates, conflicts-resolves and revalidates with zero new machinery.
- **Revocation (remove):** `sn:manage-roster … revoke` / the panel's Revoke button publish the newer, **tombstoned** version of each of the member's live grants. Replication spreads the tombstone; every node that holds the newer deleted version stops admitting the former member — at handshake and inside live sessions on the next request. **Site-admin note:** revocation is only effective once the tombstone reaches the member nodes; a member node that somehow retained only the *older live version* would keep admitting them, which is exactly the pre-existing grant-consistency model and is settled by LWW the same way grant revocation is settled for write rights today.
- **No epochs, no watermarks, no staleness budgets:** admission is a live query. There is nothing to rotate and nothing to re-key. A node whose grant records lag its peers is handled by normal replication catch-up.
- **Bootstrap hint:** a brand-new member node may handshake before its own grant records arrive. `sites.snsec_local_member_id` (set via `sn:set-member-identity`, or auto-resolved) names which local identity to present; the *responder's* roster check remains the security boundary — the hint can only make a node *ask*, never make it *be admitted*.

### 6.3 SNSEC — the quantum-resistant peer channel

**Why not TLS:** HTTPS is not guaranteed (port 15080 is plain HTTP by default), certificates are unverified (`verify => false`), and operators of shared hosting/Tor exit paths are untrusted. Security must not depend on the deployment. TLS, when present, remains as an *additional* outer layer.

**Protocol** — a TLS-shaped handshake collapsed into a single HTTP exchange per session, resumed by tickets:

```
Peer A (requester)                              Peer B (responder)
──────────────────────────                      ──────────────────────────
POST /p2p_api/v2/snsec_handshake
  { proto: "snsec-1", site_id,
    visitor_id_A, vk_B64_A,
    nonce_a, kem_pub_eph_A  (fresh X-Wing EK),
    client_address, sig_a = MLDSA_A(transcript_A) }
                                                  verify sig_a against vk_A; vk↔id binding;
                                                  site known+private+hosted;
                                                  isAdmitted(site_id, visitor_id_A)   ← THE gate
        { proto, session_id,
          visitor_id_B, vk_B64_B, nonce_b,
          kem_ct = XWing.encaps(eph_A),
          sig_b = MLDSA_B(transcript_B),
          ticket_id (resumption PSK, ttl 15 min) }
keys = HKDF-SHA256(shared, transcript_A||transcript_B, site_id)
→ K_c2s / K_s2c (XChaCha20-Poly1305), strict seq counters
```

- **Static-ephemeral KEM:** the responder encapsulates to A's *ephemeral* key, so no member holds long-lived encryption keys; compromise of a seed is still total (signing capability = the identity), but there is no encryption-key corpus to hoard or rotate.
- **Channel binding:** every tunnel packet's AAD is `{proto, session_id, seq, direction, site_id}`; the transcripts bind identities, both nonces, the KEM material and the session id. A MITM cannot move a response between sessions, sites or directions; captured packets die on the sequence counter and the ±5-minute timestamp window.
- **Tunnel:** one inbound endpoint — `POST /p2p_api/v2/snsec_tunnel` with `{snsec_packet}` = AEAD of `{endpoint, site_id, ts, payload}`. The dispatch table (`Consts::snsecTunnelEndpoints`) routes to the *existing* handlers (gossip receive, fulfilled-retrieval/crowd-query relays, data endpoints — `check_hashes_hosting_state` included); responses are always AEAD-returned to the session — a plaintext tunnel response is treated by the client as a forgery and refused. Oversized responses (beyond `snsecTunnelMaxBytes`) are refused with a classified `response_too_large` error rather than buffered without limit, and the client re-derives `transcript_B` from the response fields instead of trusting an echoed string.
- **Mutual membership:** both directions authenticate as identities the *other side* must pass its roster view on: B serves A only if A ∈ roster (responder side, authoritative); A accepts B only if B ∈ roster (requester side binding — see Bootstrap below). That single gate satisfies both requirement halves.
- **Resumption:** `POST /p2p_api/v2/snsec_resume` with the ticket (rotated on every use) — pure symmetric, no PQ work, amortizing handshakes across the gossip churn. Sessions live ≤ 1 h.
- **Bootstrap sessions:** if the requester cannot evaluate the roster at all yet — no Site Definition *and* no grant records (incl. tombstones) replicated locally — the responder's membership is unverifiable, so the session is kept **unbound** and restricted to the membership-repair endpoints `{request_modified_between_dates, request_data_endpoint, echo}`: exactly the channels that pull the grant records and Site Definition (every record still signature-verified by the existing pipeline). Once roster state is known, the binding applies on every handshake *and* is recomputed on every resume — never sticky: a peer that becomes a non-member loses full-tunnel status immediately.
- **Rejection is explicit:** plaintext/unsigned attempts on private Sites get `403 snsec_required` (data surfaces) or uniform `404` (existence probes); non-members get `403 not_member`; failures are written to the audit log and cost the offending address reputation.
- **`proto` field:** carried in every handshake/resume for *future* negotiation; "snsec-1" is currently the only version, and the client set all speak it — there is no backward-compatibility machinery.
- **Padding:** tunnel payloads padded to fixed buckets to blunt content-length analysis.

### 6.4 Enforcement matrix — where non-members are rejected

Every existing unauthenticated surface gets the same two-line gate: **is the site private? → is the authenticated requester admitted? (else reject)**.

| Endpoint | Private-Site behavior |
|---|---|
| `receive_message_endpoint_*` (gossip, v1) | `403 snsec_required` — private-site gossip travels the tunnel only; inbound handler additionally refuses any payload whose message/site does not match the session's site |
| `p2p_query_endpoint` / `p2p_visitor_files` | `403` unless admitted; served only inside the tunnel |
| `request_data_endpoint` (files/chunks/defs) | `403` for non-members; on *plaintext* v1 additionally refuses any cached object **tagged to a private site** even when the request cites a public `site_id` (content-hash fishing) — admitted tunnel sessions retrieve freely |
| `resource_upload_endpoint` | justification check **plus** admission — uploads arrive via the tunnel, where the session's visitor was admitted |
| `request_modified_between_dates` (replication feed) | tunnel-only for private sites; roster re-checked on every request |
| `receive_fulfilled_crowd_query` / `receive_fulfilled_retrieval` (relay ingest) | `403` for private sites unless delivered inside a tunnel session (relayed payloads flow the tunnel when the involved site is private) |
| `check_hashes_hosting_state`, `check_site_hosting_state/eagerness` | uniform `404 not_found` to non-members — private sites refuse to confirm existence |
| `/announce` (trackers) | **unchanged** — announces are content-free by design; a returned address grants nothing |
| Passive action-order stream | unchanged for public sites; private-site orders flow inside SNSEC (session replaces the poll token) |
| Browser serving on non-member clients | nothing to serve: content of an unknown/foreign private site is never fetched or hosted there (§6.6) |
| Browser serving on member clients | **identical to a regular site** — `site_Requires_Authentication` is *not* forced by privacy; whatever the site config says, holds |
| `site_api/v1/*` | per site config like any site; the privacy gate applies to the *data plane*, not the local browser plane |

Default posture: **fail closed** — a client that cannot evaluate the roster (site unknown), holds no usable AEAD, or finds no local member identity hosts nothing, serves nothing and silently refuses everything for that site. The `is_private` flag is always re-derived from the **newest** Site Definition version on ingest, so an out-of-order or replayed older definition can never silently turn enforcement off; and a node that merely replicates a private Site Definition bootstraps as **not-to-be-hosted** — hosting remains an explicit opt-in.

### 6.5 Storage, chunking and IPFS boundaries

- **At rest on a member node: plaintext, like any other site.** Replicated rows live in `visitor_records`/site SQLite; chunks in the shared `cached_resources` pool. Members are trusted endpoints (§5); there is no group key to hide these copies behind, and inventing one without rotation would be theater.
- **Site tag for the enforcement points:** chunks and uploads that originate from a private site carry `cached_resources.site_id` — set on publish, visitor upload, tunnel upload ingest, tunnel retrieval fulfillment, and whole-file join rows. This powers (a) the `request_data` anti-fishing refusal above (plaintext probes only — admitted tunnel retrievals always pass) and (b) the IPFS gate below. Rows first created for a public site keep their public tag — content genuinely shared across sites stays publicly retrievable by its public reference (Q7).
- **No IPFS publishing of private-site content.** `ChunkService::saveChunkAndHash` and the publish flow skip `IPFSService::publishToIpfs` whenever the content is being stored for a private site: gateways never receive the bytes, and rows keep `ipfs_hash = NULL`.
- **Limits parity:** record size, chunking, site storage accounting and the existing limits apply unchanged — private Sites have no separate quota.

### 6.6 Discovery and topology — public plane, private data

**Design decision:** privacy is a property of *data and admission*, never of *topology*. A private Site behaves on the discovery layer exactly like a public one.

- **Public trackers, unchanged:** private Sites announce `info_hash = sha1(site_id)` to the same global and `prefered_Trackers` as every other Site. An observer learns *that* a Site exists and *which nodes host it* — public metadata by design. It grants nothing: every endpoint behind those addresses enforces SNSEC + roster (§6.4). A stranger holding the complete host map still receives refusals from every byte.
- **DHT-ready by construction:** the planned DHT becomes one more untrusted candidate feed into the same mix. Nothing in SNSEC or admission depends on *how* an address was learned.
- **Candidates vs. trust:** tracker/gossip results enter `PeerMixService` as candidates. Outbound traffic *prefers* handshake-verified member peers (`site_peers.member_verified_at`, stamped by **both** sides of a successful SNSEC handshake — see Q9) and falls back to the rest; the **responder-side roster check is the security boundary**, not the provenance of the candidate list. Non-member hosts in the mix cost nothing but a rejected handshake and a reputation hit.
- **Super-seed genesis:** the owner publishes the Site and seeds it — first host, first responder. As member nodes replicate and announce, they take over seeding; from then on the owner may run passive or offline indefinitely. Any single up member is enough for a newcomer to bootstrap.
- **SitePeer gossip stays signed:** not to hide peers (addresses are public via announces) but so no one can *forge* host records into member mixes.
- **Tor/onion peers:** fully supported — SNSEC works end-to-end over `.onion`; identity, not reachability, gates membership.
- **Residual, accepted:** announcing hosts are publicly mappable. Optional per-node discretion: Tor, passive mode, or `announce_private_sites = false` (a node that consumes but is not found).

### 6.7 Replication, sync and the experience — regular sites with a gate

- Signature verification (`IntegrityService`, `PermissionService`) runs byte-identical to today's pipeline after SNSEC admission. Grant records keep their admin gate — the *same* gate that now defines membership.
- LWW timestamps, replication sessions/watermarks, crowd-query quorum deadlines, chunking: all reused unchanged. Private-site traffic simply arrives and leaves through the tunnel instead of the v1 endpoints; the existing `roster_unbound`/`not_member` reasons propagate as ordinary peer-failures into the retry/mix machinery.
- **Outbound routing:** one decision point — `PeerTransport::post($peer, $site_id, $endpoint, $params)` — returns the tunnel answer for private sites (`SnsecClient::call`) and the plain v1 response otherwise, used by the hosting/hash probes (`check_site_hosting_eagerness/state`, `check_hashes_hosting_state`) in the publish fan-out and `verifySitePeer`; the high-volume query, feed, retrieval, upload and gossip senders branch inline on `SnsecGuard::isPrivateSite`. Passive relays (`responseToActivesAction`, fulfilled crowd-query/retrieval dispatch) carry private results only through the tunnel. Public sites keep the v1 path untouched.
- **The member experience:**
  1. **Member gets identity externally** → seed backup exactly like today.
  2. **Admin grants membership** → the grant record replicates; within the normal sync interval the member's client sees it and is admitted everywhere the tombstone/live state says so.
  3. **Member browses** `http://<site_id>.snet.localhost:15080/` on their own client → first visit: the client scrapes announces, handshakes to member peers, fetches Site Definition, records and chunks via SNSEC, builds the local site DB — the same `/retrieving` progress UX as public sites.
  4. **Site frontend** (SPA, static files, Site API, uploads, grants) behaves identically; visitor authentication and size behavior are the site's own configuration, not a privacy side-effect.
  5. **Non-member** visiting the same URL on their client: site unknown or refused — nothing retrieves, nothing to browse. The site's *content* is indistinguishable from absence for an outsider; only swarm-level hosting (an opaque `sha1(site_id)` announce) is publicly visible, by design.
  6. **Removal:** former member's client stops being admitted at handshake and inside live sessions; it receives no further updates; its stale local copy simply ages out (purge/storage management follows the same rules as any site's data).

---

## 7. Functionalities in the Serveronet Client

The deliverable of this concept — an inventory of client additions, keyed to the subsystems they touch. (O = new, M = modified, U = unchanged-but-reused.)

### 7.1 Cryptographic core (`PQCryptoService` + `App\Support\SNSEC`)

- **AEAD + KDF layer (O):** `Aead` — XChaCha20-Poly1305 (native `ext-sodium` preferred, pure-PHP `sodium_compat`/openssl AES-256-GCM fallback), constant-time compare, fail-closed `usable()`. `KeySchedule` — HKDF-SHA256 session keys (K_c2s/K_s2c), ticket key derivation, transcript builder. `Shake` is not needed and does not exist.
- **KEM operations (M):** ephemeral-only X-Wing `keygen / encaps / decaps` exposed through `PQCryptoService`; **no** seed-derived static encryption keys.
- **Transcript signing (U):** existing `MLDSA65_sign` over `decrypt(encrypted_seed)` for both handshake legs.

### 7.2 Membership and admission

- **Site config key (M):** `site_Is_Private` inside the signed Site Definition — denormalized to `sites.is_private` at publish and on ingest of Site Definition records. No other privacy-related config keys.
- **`RosterStore` (O):** grants-derived view — `grants / granteeIds / adminIds / memberIds / isMember / hasGrantKnowledge / rosterEntries` (admin view incl. revoked).
- **`MembershipService` (O):** `isAdmitted(site_id, visitor_id)` (fail-closed, single API at every gate) plus the enrollment helpers `publishMembershipGrant(site, signer, grantee, table=_sn_membership)` and `revokeMembership(site, signer, member)` which sign, store and gossip grant records through the existing visitor-record pipeline.
- **`SnsecIdentityResolver` (O):** picks the local identity to present for a site: owner seed → any local Visitor that is a member → `snsec_local_member_id` hint (bootstrap only).
- **Integrity rules (U):** grant records keep the existing admin gate and validation; nothing new to verify.

### 7.3 Peer channel and transport (SNSEC)

- **Endpoints (O):** `p2p_api/v2/snsec_handshake`, `/snsec_resume`, `/snsec_tunnel` (own rate-limit budget, CSRF-exempt like other p2p APIs).
- **`SnsecClient` (O):** outbound handshake/resume state machine, per-peer session store (`snsec_peer_sessions`, with independent `ticket_issued_at` TTL), tunnel request/response codec, bootstrap-endpoint restriction with recomputed (never sticky) binding, plaintext-response refusal, client-side transcript re-derivation.
- **`PeerTransport` (O):** the outbound decision point shared by the probe/verify callers (tunnel vs v1).
- **`snsec_admitted` middleware (O):** inbound gate — packet decode, session lookup, seq/AEAD/ts checks, **roster re-check per request** (revocation lands mid-session), request hydration, authenticated response re-encryption; never emits plaintext for private traffic.
- **`SnsecTunnelController` (O):** dispatches the allow-listed inner endpoints into the existing handlers with the session's site bound; refuses cross-site payloads.
- **Outbound retrofit (M):** `ClientController`, `QueryController`, `ReplicationController`, `BackgroundProcessingController`, `PassiveClientController` and the publish-fanout/verify probes route private-site calls through `SnsecClient` (directly or via `PeerTransport::post`).
- **Peer models (M):** `sites.snsec_local_member_id`; `site_peers.member_visitor_id`, `member_verified_at`; session tables `snsec_sessions` / `snsec_peer_sessions` (keys stored `encrypt()`-at-rest, like all seeds); `audit_log` table (age/row-count capped). `cached_resources.site_id`; roster-evaluation indexes on `visitor_records (site_id, is_grant_record, grantee_visitor_id)`, `site_peers (site_id, member_verified_at)`, `content_retrievals (retrieval_id)`.

### 7.4 Administration UX and provisioning

- **`/admin/private_sites` menu (O):** a navbar dropdown grouping three surfaces — **Private Site Membership**
  (`/admin/private_sites/membership`, the UI twin of `sn:set-member-identity`: pick a known site, or create a
  site shell from `site_id` and bind a locally-held member identity, marking the site private), **Private Sites
  Ownership** (`/admin/private_sites/ownership`: per-site roster from grants with live/revoked/owner/admin states,
  enroll-by-`visitor_id`, revoke-as-tombstone with the semantics spelled out for site admins, and the
  seed+`visitor_id` invite download), and a dedicated **Audit Log** grid (`/admin/private_audit`, a
  `livewire-powergrid` table with reload / bulk-delete / clear-all and 3-second autoreload like the app's other
  grids).
- **Publish flow (M):** "Private Site" checkbox on developed-site publishing; refuses when no AEAD is usable; sets the config flag and `sites.is_private`; nothing else changes (no forced auth, no genesis ceremony).
- **Console (O/M):** `sn:gen-identity` (seed + id + vk, offline), `sn:manage-roster {site} list|enroll|revoke`, `sn:set-member-identity {site} {visitor}` bootstrap hint.
- **Client setting (O):** `announce_private_sites` (link discretion only). There is deliberately no SNSEC on/off switch: private-site operation is unconditional and fail-closed.
- **Audit & reputation (O):** refusals, handshakes, resumes, enrollment/revocation and admin actions land in `audit_log`; rejected addresses take reputation hits.

### 7.5 What is explicitly *not* added

No Site Content Key or any group encryption; no membership epochs, rotation, re-wrap or key envelopes; no Identity Public Bundles or static KEM keys; no new record/message types (membership rides `visitor_record` grants); no capability negotiation or version-fallback paths; no new database engine, no change to envelope signature semantics, no CA/PKI, no tokenization, no separate visitor-auth or quota behavior for private sites.

---

## 8. Lifecycle Sequences

**Publishing a private Site**
1. Owner checks "Private Site" → config flag + `sites.is_private`; publish proceeds exactly as a regular site (chunks cached plaintext but tagged, **no** IPFS publish).
2. Owner super-seeds: announces to the standard trackers, answers handshakes from whoever the roster admits (owner + admins so far).

**Onboarding a member**
1. Out-of-band: `sn:gen-identity` → member keeps the seed, sends `visitor_id` to the admin.
2. Admin enrolls (panel / `sn:manage-roster`) → signed grant record gossips and feeds like any record.
3. Member client (hint via `sn:set-member-identity` until the grant syncs) scrapes announces → handshake → admitted by any member node → bootstrap session pulls feeds → grant lands → full tunnel operation: replicate, query, retrieve, upload, announce, host.

**Revoking a member**
1. Admin revokes → tombstoned versions of the member's grants publish and replicate.
2. Every node holding the newer tombstone refuses the former member at the next handshake **and** on the next request inside live sessions. Further updates: blocked.
3. The former member keeps its old local data (plaintext, aging) — documented residual; no protocol promise beyond update exclusion.

**MITM / replay attempts:** transcript-bound AEAD fails verification at the receiver → drop, audit, reputation hit; plaintext of a private Site is never served, and tunnel responses are always ciphertext-bound to the session.

**Offline member returning:** re-handshake against current grants; replication watermarks fetch the missed interval like any stale peer; tickets (≤15 min) have expired — full handshake, cheap and rate-budgeted.

---

## 9. Compatibility and Rollout

- **Public sites: zero behavior change.** v1 endpoints keep serving them.
- **All clients speak SNSEC:** there is no backward-compatibility layer, no capability discovery and no protocol-version negotiation beyond carrying `proto: "snsec-1"` for the future. Deployments upgrade together; the feature ships on a fresh database (`migrate:fresh`) and a cold cache.
- **Phasing:**
  - **P1 — Channel + gate (this release):** SNSEC handshake/resume/tunnel, grants-derived roster, admission at every surface, enforcement matrix, audit, admin panel, member tooling, IPFS/publishing boundaries.
  - **P2 — UX polish:** roster diff views, last-seen peer aggregation, browser-side gateway for enrolled members (R7), audit retention/exports.
  - **Later:** DHT as one more candidate feed (no protocol change), optional at-rest hardening per site-DB (orthogonal to privacy admission), MLS-style channels if forward secrecy is ever demanded (a protocol-level reconsideration, not a Lite gap).

---

## 10. Risks and Open Questions

| # | Risk / question | Posture |
|---|---|---|
| R1 | **Tombstone propagation delay:** a revoked member is refused only by nodes holding the newer deleted grant. | Revocation records ride priority gossip + feeds; live sessions die on next request at refusing nodes. Administrators are shown the semantics in the panel. This is the grant system's existing consistency model, not a new one. |
| R2 | **Former member retains old plaintext:** update exclusion ≠ data recall. | Accepted boundary (§5): the promise is "non-members receive no further updates", endpoint compromise/out-of-recall is explicitly out of scope. Site admins may rotate *content* (new entity versions) where a byte-level erasure guarantee is needed. |
| R3 | **Metadata:** endpoint names inside tunnel, timing, peer counts still visible (padding helps but is not a guarantee). | Tunnel inner-encrypts all URLs/params beyond one endpoint; padding buckets; Tor/onion for link layer when needed. |
| R4 | **Bootstrap window:** a cold member cannot verify responder membership until its grants sync; it trusts signature-validated data from an unbound responder. | Unbound sessions are restricted to membership-repair endpoints; every record keeps full ML-DSA verification, so a lying responder can only starve or lie with owner-signed data it already legally holds — never forge. Once grants land, binding is enforced on every handshake/resume. |
| R5 | **Genesis availability:** while the swarm is thin, only owner/admin nodes host. | Super-seeding model as documented; members must be enrolled and online to widen the swarm — P2P availability inherited honestly from public sites. |
| R6 | **Site admin misbehavior** (grant to attacker?). | Admin = owner-trusted by the existing `site_Admin_Signers` model; grants double as membership is *the* design (auditable via grant history + `audit_log`). Owner override unchanged. |
| R7 | **Non-member browser access to private sites** (remote visitors without a member client). | Explicit limitation: private-site browsing requires a member client (or P2 gateway option). |
| R8 | **Announced hosts publicly mappable** (traffic analysis, targeted disruption). | Accepted for decentralized discovery (G8); discretion options per node (`announce_private_sites=false`, Tor, passive). |
| R9 | **Shared content across public/private boundary** (same hash on both). | Q7: public reference keeps the chunk retrievable publicly; no plaintext leak beyond content already public. |

---

## 11. Discussion — Questions & Answers

### Q1. What happens to a member node that comes back online after a long offline period, during which grants were added and revoked?

**Re-admission is a re-sync, not a lockout.** The returning client handshakes signed with its own identity; admission is evaluated by the *responder* against *its* current roster view:

- **Still a member:** admitted immediately; replication watermarks (`*_replication_end_ts`) fetch the missed interval via the usual catch-up feeds; LWW merges any concurrent writes. There is no epoch to catch up on and no key to re-obtain — that whole class of state is gone.
- **Revoked while offline:** the current roster no longer contains it → `403 not_member`, permanent until re-granted. Its local data simply ages.
- **Sessions/tickets:** SNSEC tickets (~15 min TTL) have expired — expected; full handshakes at reconnect are cheap and rate-budgeted.

### Q2. How does a new member discover peers? Does a tracker or a peer client have to be added manually?

**Neither.** A private Site discovers peers **exactly like a regular Site**: announce/scrape `sha1(site_id)` on global + `prefered_Trackers` (DHT later). Tracker results are **candidates, not credentials**: the client attempts SNSEC handshakes against them; member hosts answer (admitting only rostered requesters), everyone else is refused. The enrollment exchange carries only `site_id` (+ the member's own seed, kept by the member). Genesis is super-seeding, torrent-style. Each client additionally prefers its last handshake-verified member peers (`site_peers.member_verified_at`) in the outbound mix. If no host is up, the client retries — identical to a regular Site whose only seed went offline.

### Q3. Serveronet targets Shared Hosting. How does this work on limited resources like memory and CPU?

Private Sites Lite is *cheaper* than any encryption-at-rest design:

- **Per-record plane — unchanged.** No new per-record asymmetric or symmetric work at all: signing/verification is the existing baseline, and records flow plaintext *inside* the AEAD tunnel (one stream cipher pass per tunnel packet, native-speed).
- **Asymmetric PQ is per-session, not per-request.** X-Wing keygen/encaps + transcript signing once per handshake, amortized by 15-minute resumption tickets (≤ ~4 handshakes/hour/peer); peer mix capped; per-site live-session cap (64) bounds memory.
- **No rotation workers:** there is nothing to re-wrap or re-key — the re-wrap/purge machinery of heavier group-key designs simply does not exist.
- Chunk serving is regular plaintext streaming from the cache — no decrypt-on-serve path.

Net: steady-state cost of a private site ≈ public site + one AEAD pass per tunnel packet. Fail-closed refusal (no AEAD → no private-site operation) replaces degradation.

### Q4. Is the libsodium extension required or is there a polyfill available?

**Preferred: native `ext-sodium`** (`crypto_aead_xchacha20poly1305_ietf`), bundled since PHP 7.2 and the client requires ≥8.3. **Fallback:** the already-vendored `paragonie/sodium_compat` implements XChaCha20-Poly1305 in pure PHP; if even that is unavailable, `openssl aes-256-gcm` serves as the AEAD. The KEM/signature side never depends on libsodium (`paragonie/pqcrypto_compat`, pure PHP, or native `ext-pqcrypto` when present). **Fail-closed rule:** a node with no usable AEAD refuses to host or serve private Sites and logs the reason — it never silently downgrades to plaintext.

### Q5. How exactly does revocation work, and what must a site admin know?

Revocation **is** grant revocation: publishing the newer, deleted (tombstoned) version of the member's grant record(s). Consequences the admin must understand:

1. A node admits a member iff *its own* roster view says the grant is live — so the former member keeps being admitted by any node that has **not yet replicated the tombstone**. Replication delay = admission window (R1).
2. Nodes holding the newer tombstone refuse the former member at the next handshake and kill live sessions at the next request — no waiting for expiry, no watermark negotiation.
3. If the member's node somehow *retains only the older live version* (e.g., frozen, partitioned), that node would keep admitting them locally — LWW gives the tombstone precedence wherever both versions meet, which is exactly the grant model already trusted for write rights.
4. The former member's disk keeps previously synced content in plaintext (R2). "Becoming non-member blocks receiving further updates" is the promise; erasure is content rotation.

### Q6. Why not encrypt the data at rest, like serious systems do?

Because without rotation, at-rest encryption is theater, and rotation is the complexity this design rejects. All plaintext copies of a private site's data live on machines whose operators are, by definition, members — the same trust boundary the roster enforces; an attacker who owns a member node already owns the plaintext. What *leaves* the boundary (the wire, gossip staging, trackers, IPFS) is either inside SNSEC or (IPFS) never sent at all. The honest trade-off is in the other direction: a revoked member keeps its old local bytes, which crypto-at-rest *with* epoch rotation would have withheld from them post-rotation. The Lite position: rotation, key distribution, re-wrap workers and forward-secrecy bookkeeping are more machinery than the community model warrants, the security promise is stated precisely (update exclusion, not recall), and content-level rotation remains available to site owners when a byte-level guarantee is truly required.

### Q7. What happens when the same file — e.g. a popular JS library — is on both a private and a public Site?

With plaintext caching, the shared content-addressed pool means the same object serves both — and that is fine *because* a public Site's signed definition already discloses the hash to the world: content reachable via a public site reference is, by definition, public. Enforcement consequence: `cached_resources.site_id` records the *first* publishing context. A row first stored from a public site stays publicly retrievable; a row first stored from a private site refuses plaintext `request_data` probes (even with a forged public `site_id`) and is never IPFS-published. A member node's private-site fetches always travel the tunnel regardless of tagging, so availability across the boundary is preserved: the swarm answers from whichever peers (public or member) legitimately hold the copy.

### Q8. Is the Site Definition sent to other peers without checking membership? If not, how is `is_private` derived — since Sites are created with `is_private = 0` by default?

**Yes, the Site Definition is exchanged before membership is (or can be) known — and that is necessary, not an oversight.** The definition is the signed artifact that *announces* `site_Is_Private = true`. A node cannot refuse to learn a Site is private before it has read the thing that says so; membership enforcement can only begin *after* the privacy fact is known locally. So the definition rides the ordinary, unauthenticated gossip plane exactly like a public Site's definition, and it is the seed from which every subsequent gate is derived.

**How the flag is derived.** Each node stores a denormalized `sites.is_private`, created as `0` (public). On ingest of a `site_definition` record, `P2pReplicationService::refreshIsPrivateFlag()` reads the **newest** definition's `site_config_json.site_Is_Private` and writes `is_private` accordingly. A site never seen locally that turns out private is bootstrapped with `is_private = 1`, `is_hosted = 0`, **`is_to_be_hosted = 0`** — i.e. learning a Site is private makes the node *aware* of it and *not* a volunteer host. From the moment `is_private = 1` is set, every §6.4 gate applies: the node serves nothing, fetches nothing and gossips nothing for that Site outside admitted SNSEC sessions. The owner's own node sets the flag directly at publish. The rule follows the newest signed version, so an out-of-order replay of an older (pre-private) definition can never silently flip enforcement back off.

**Why this openness is safe.** The definition is *authentic, not secret*:
- **Authenticity:** `IntegrityService` accepts a definition only if the signer's verification key hashes to the Site ID (`H::verKeyToHashedId(signer_vk) === site_id`) — i.e. only the **owner** (the identity that *is* `site_id`) can author it. A non-member cannot forge, inject, or downgrade the flag; only a fresher owner-signed definition can change it. The confidentiality guarantee never depended on hiding this record — it depends on the owner being its sole author.
- **No content in the definition:** it carries title, description, config, the admin id list, and the **file listing as sha256 hashes** — not bytes. Every one of those hashes is retrievable only through membership-gated `request_data`/`p2p_query`, and the referenced chunks are tagged and never IPFS-published. Knowing a private file's hash grants nothing; it is a pointer, not the payload.
- **What is actually exposed to a non-member who receives the gossip** is the Site's *existence and public metadata* (name, admin `visitor_id`s, file hashes) — the same class of information the model already treats as public (§6.6, R8: `site_id` and the host set are visible on the tracker plane). It cannot read a single byte of Site content, cannot become a host by default, and cannot use the definition to impersonate.

**Where membership gating does begin:** at *content and exchange* — visitor records, resources, chunks, queries, replication feeds, hosting probes, uploads (§6.4). Those are the private parts, and none of them is served or fetched unless `isAdmitted(site_id, visitor_id)` passes on a live SNSEC session (or, for records already in flight, unless the record is a legitimate owner/admin/grantee-signed write the node is entitled to store). The privacy of a Site is enforced at its data plane, not by hiding the definition.

**If the owner also wants to minimize even the metadata's reach:** discovery of the definition is point-to-point gossip and announce — with `announce_private_sites = false` (and/or Tor/passive mode) the node neither publishes its hosting nor scrapes for strangers, so the definition only flows to peers it deliberately introduces. In the limiting case a new member is introduced directly (owner pushes the definition inside a granted session), and the Site's `site_id` never appears on a public tracker at all. This is the optional link-discretion posture; the default assumes public discovery and keeps content private.

**The ordering guarantee this yields:** visitor records and resources are **never stored for an unknown Site** — `handleIncomingVisitorRecord/Resource` return early when no local `Site` row exists (and unless the site is explicitly to-be-hosted or the save is forced) — so the only artifact that ingests freely into a cold node is the definition itself, and its ingestion sets `is_private` *before* any data surface can be evaluated on that node thereafter. In the normal member bootstrap the order is definition → records → chunks, so the flag is in place before the node holds anything it could serve; where an admin adds a member site manually, the row is empty until the (gated) sync fills it. Enforcement therefore never has to race its own bootstrap.

### Q9. What is the logic behind `markMemberPeer()` — why does a successful SNSEC handshake create or update `member_visitor_id` / `member_verified_at` on a SitePeer, including rows that don't exist yet?

**The short version: the handshake is the strongest piece of peer evidence the node ever gets, and `SitePeer::noteMemberVerified` converts it into durable swarm knowledge — a claim no other source can produce.** Tracker scrape results and gossiped `site_peer` records are *assertions* ("this address claims to host the site"); an authenticated handshake is a *fact* ("a rostered identity, proven by its ML-DSA transcript signature and accepted by the roster, is live at this address right now"). The write is a single shared helper invoked from **both sides** of a verified exchange, each past its own gates:

- **Responder side** (`SnsecController::markMemberPeer`, end of `handleHandshake`): the requester's signature verified, `vk↔visitor_id` binding held, and `isAdmitted` passed against *our* roster — we stamp the requester's self-reported `client_address`.
- **Requester side** (`SnsecClient`, after handshake **and** after resume): the responder's transcript signature verified against its self-certifying key, *and* `responder_roster_bound` true — i.e. our own roster view confirms the peer we dialed is a member — we stamp the address we dialed.

The per-branch decisions:

- **Keyed on the peer's *canonical* address, never the socket.** The row is matched by `H::a($client_address)` — the requester's self-reported public dial URL, normalized the same way every other subsystem (PeerMix, outbound dialing, trackers) keys rows. Members are frequently NATed or passive: the connection's source IP is usually *not* an address anyone could dial back. The raw IP is used only as a last resort, and only as a join key into the existing `peers` table to recover the known URL for it; if that mapping doesn't exist, the method returns without writing anything. Fabricating a SitePeer row out of an undialable IP would poison the address-keyed table; if no resolvable address exists, the marking is simply skipped — it is bookkeeping and must never affect an already-admitted session.
- **Existing row → update the attribution, never rewrite `source`.** A tracker- or gossip-sourced row keeps its provenance (where the *address* came from), and the handshake layers the authentication fact on top: `member_visitor_id = <who>, member_verified_at = now()`. Provenance and verification are orthogonal columns because they answer different questions; overwriting the origin would erase discovery history.
- **No row → create it with `source = 'snsec'`.** Here the observation *is* the source: we did not learn this address from a tracker or a gossip record, we witnessed a member at it. Creation matters most for the link-discretion posture: a site with `announce_private_sites = false` (or a stale/absent tracker) has **no other host feed** — inbound authenticated handshakes are the only way its member swarm ever becomes enumerable. Without this insert, every such host fact would be seen and discarded, and the roster panel / member-preferred peer mix would have nothing to work with after a restart.
- **`archived_at = null` + `last_successfully_verified_at = now()`.** `SitePeer` archiving is the table's soft-delete, and the periodic `verifySitePeer` loop archives rows whose probes fail — including, sometimes, live member rows failing transiently. A successful handshake from that peer is strictly stronger liveness evidence than any probe outcome, so it un-archives and stamps the row: a cryptographically verified presence must not be second-guessed by an older probe result.

**Who consumes the markers:** `PeerMixService` orders private-site peer selection by `member_verified_at` (dial the members we have *proven* before the unverified candidates); the admin panel surfaces `member_visitor_id` for "which identity sits behind this address" auditing; probe/verify flows reuse the row instead of rediscovering it.

**The safety posture that makes all this permissible:** the markers are **advisory routing and display state, never admission input**. `isAdmitted` reads only the grant-derived roster (plus owner/admin config) — nothing consults `member_verified_at` when deciding whether to serve. Consequently: (1) only an already-rostered member can create or refresh a marker (on the responder side its *authoritative* roster admitted the requester; on the requester side the responder had to pass the requester's own roster-binding check); (2) a member lying about its own `client_address` gains nothing — the record only says "someone claiming identity X offered address Y", and if Y does not answer dials as X, the next real handshake overwrites the attribution; and (3) a revoked member's stale marker degrades gracefully — the row lingers as a last-known fact (PeerMix may dial it once and be refused; the refusal path leaves the marker to age), while admission itself stays fail-closed because it never trusts this table.

**Why this must happen on the requester side, not just the responder side.** `getMemberPreferringPeerMix` is a *dial-time* optimization on the node that is about to connect — so the verified set has to be populated by the connections **this** node *initiated*, not only by handshakes that happened to *arrive* at it. A node that is primarily a client (a just-enrolled member, a NATed peer behind a passive connection, a fresh host that has not yet announced) would otherwise accumulate **no** `member_verified_at` rows at all and fall back to raw tracker candidates forever — the member-preferred mix would never engage for exactly the peers that need it most. The requester therefore marks its dialled peers after a verified handshake, and *refreshes* the timestamp on each successful ticket resume so an actively-used member peer keeps its recency ranking (and is un-archived).

**The bootstrap seed.** On a cold member's very first attempt the roster is not yet synced, so most responders are unbound and are correctly *not* marked. The one that always binds is the **site owner** (its `visitor_id` equals `site_id`, which `RosterStore::isMember` treats as a member unconditionally) — typically the super-seeder the owner left online at genesis. Marking the owner's address on the requester side gives the newcomer a verified peer to prefer, from which it syncs the Site Definition and grant records; once the roster is populated, subsequent handshakes to ordinary members bind and enter the mix too. So the member-preferred mix self-seeds from the owner and widens as the member graph replicates — closing what was otherwise a chicken-and-egg gap between "we only prefer verified peers" and "verification is only recorded by responders."

**Why the responder does not re-mark on resume:** the responder's `handleResume` carries no fresh `client_address` presentation (it resumes a session the requester established at handshake, addressed by ticket), so the requester's address was already stamped in the handshake path. Re-stamping there would add no information and could rely on a source socket that is not the peer's dialable URL. The requester *does* refresh on resume because it is the one that already knows the correct canonical address it dialled.

---

## 12. Summary

Private Sites reuse everything that makes Serveronet work — PQ signatures, hash-chained records, grant permissions, tracker discovery, replication and crowd queries — and wrap them with two new, orthogonal controls that today do not exist anywhere in the stack: **roster-based peer admission over a post-quantum application-layer channel** — who may talk to me about this site, in a conversation nobody on the path can read or forge. The roster *is* the grant ledger, so membership is a dynamic, admin-signed dataset that already replicates, resolves conflicts and revokes correctly, rather than a parallel system of epochs, group keys and rotation workers. Discovery stays public: private Sites announce through the same trackers — and the planned DHT — as any other Site, the owner only super-seeds at genesis, and no privileged node must ever stay online afterwards. *A site is private exactly as long as its grants say it is* — losing membership means receiving nothing further — and an outsider, on the wire or on a stranger's node, cannot distinguish a private site's data from its absence.
