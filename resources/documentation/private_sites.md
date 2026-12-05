# Private Sites
## Introduction

A **Private Site** is a Serveronet Site whose content is shared only with its **members**. Public Sites replicate their data and files to anyone on the network who asks; a Private Site replicates and answers **only between member identities**, over an encrypted, mutually authenticated peer channel called **SNSEC** (Serveronet Secure Channel).

The site itself does not change: same Site Definition, same records, same Site API, same replication and crowd queries. What changes is *who may exchange data* about the site:

- **Membership is the roster of grant records.** A member is any identity that holds a live grant record on the site — plus the Site Owner and the `site_Admin_Signers` automatically. Enrolling a member means publishing a grant record; revoking means publishing its deleted version. There is no separate membership system to keep in sync — the roster is ordinary signed data that already replicates across the swarm.
- **Non-members are refused at every peer-facing endpoint**, with everything written to an audit log. Losing membership blocks *further* updates immediately on every node that has seen the revocation.
- **Everything about a private site travels encrypted** at the application layer — even over plain HTTP, hostile proxies or Tor. Confidentiality never depends on HTTPS being present.
- **Discovery stays public.** A private site announces on the same BitTorrent-style trackers as any other site. Observers can learn *that* a site exists and *which nodes host it* — never *what it contains*. Every byte behind those addresses is roster-gated and transport-encrypted.
- **No central infrastructure.** The owner publishes and super-seeds the site once; afterwards member nodes carry the swarm, and the owner may go passive or offline entirely.

Private sites need no special site development. A site becomes private by checking one box when publishing.

## Steps for a New Member

To join a Private Site you need two things from the site's Owner or Admin: the **Site ID** and an **enrollment** (a grant record published for your `visitor_id`).

1. **Have an identity.** If you do not use a Serveronet Client yet, install one (see *Installation and Deployment*). Any existing Visitor Identity works; you only share its public `visitor_id` (52 characters) with the site admin — never your Private Seed.
   Alternatively the admin can generate an identity for you and hand you its seed (see *Member bootstrap* below).
2. **Give the admin your `visitor_id`** (from your Visitor list in the Client) and wait to be enrolled.
3. **Open the site in your Client** as usual: `http://<site_id>.snet.localhost:15080/`. On a first visit your client finds hosting peers through the normal discovery process, performs a secure handshake with a member node, and replicates the Site Definition, records and files through the encrypted channel. You will see the same *retrieving* progress as on a public site.
4. **If your grant record has not synced yet**, your client can still bootstrap: it joins with a restricted session, pulls the membership records, and once your grant arrives full access is available automatically. On a brand-new site shell the Client Owner can also mark which local identity should handshake for it (Admin menu → **Private Sites → Membership**) so the very first connection presents the right identity.
5. **Use the site like any other**: browse, post records, upload files — subject to the site's own authentication and rights settings. Being a member grants reading/replication rights; write rights still come from Grant Records.
6. **Returning after being offline** works like any stale peer: your client re-handshakes and catches up missed updates via replication feeds. If you were revoked in the meantime, nodes refuse you and you receive no further updates.

## For the Site Owner and Admin

All administration is under the navbar **Private Sites** dropdown, with three pages: **Membership**, **Ownership**, **Audit Log**. The same operations exist on the command line (`sn:gen-identity`, `sn:manage-roster`, `sn:set-member-identity`).

### Publishing a Private Site

1. On the **Developed Sites** page, publish your site as usual and tick the checkbox **"Private Site (SNSEC-gated to granted members)"**. Nothing else about publishing changes — no forced visitor authentication, no separate quota.
2. The site is marked private immediately: your client will serve and fetch its data only for admitted members, and its content is **never published to IPFS**. (The publish is refused if your client has no usable encryption support — private operation never silently downgrades to plaintext.)
3. The owner and everyone listed in `site_Admin_Signers` are members implicitly.

### Super Seeding

After publishing, your node is the only host. It **super-seeds** the site: it announces on the standard trackers and answers handshakes from whoever the roster admits. As you enroll members and they replicate and announce, they take over hosting — from then on you may run passive or go offline entirely. Keep your client online until at least one member node has synced the site. Members must be enrolled and online to widen the swarm.

### Enrolling Members

Go to **Private Sites → Ownership**, pick your site (use **Switch site** if you host several) and use **"Enroll a member (grant membership)"**:

1. Enter the member's **visitor_id** (52 chars).
2. Optionally name a **Grant table**. Leaving it blank grants a **membership-only** record (table `_sn_membership`) — access to the site, but no write rights. Naming a real table (e.g. `posts`) doubles as that table's write grant.
3. Press **"Enroll (publish grant)"**. The grant record is signed by the owner/admin seed, stored and gossiped like any other visitor record, and spreads through the swarm on its own.

**Member bootstrap — generate an identity for a new member:** on the same page press **"Download new member identity"**. You get a JSON file containing the seed, the `visitor_id` and the verification key. Send only the **`visitor_id`** to the enrollment form (or enroll via CLI), and hand the **seed** to the member out-of-band — they paste it into their Client's Visitor registration ("Private Seed (base64)") to *become* that identity. Anyone who knows the seed controls the identity.

### Making This Client Join a Site as a Member

If your own client should host/browse a site that lives elsewhere, go to **Private Sites → Membership** and bind a locally registered identity to the site — the "handshakes as" identity your client presents when joining the swarm:

- **Known site: assign member identity** — pick the site from the dropdown, enter the member `visitor_id` that exists on this Client, press **"Set Member Identity"**.
- **New site: create + assign** — paste the 52-char Site ID and `visitor_id`, press **"Add Site & Set Identity"**. This creates the site shell exactly like a first visit would, marks it private and binds your identity; background replication takes it from there.

The table **"Current member identities"** lists all bindings. Note: this only tells your client *which identity to ask with* — the responding node's roster is the real gate; an unenrolled identity is still refused.

### Revoking Members

In the roster table on **Private Sites → Ownership**, each member shows a **State** (granted / revoked / owner / admin), their grant tables, grant records and last update. Press **Revoke** on a granted member. What happens, as the confirmation dialog says: their live grant records are **tombstoned** — newer, deleted versions are published and replicate through the swarm. Every node that holds the newer deleted version refuses the former member at the next handshake and inside live sessions on the next request, so they receive **no further updates**.

Two semantics every admin must understand:

- **Propagation delay:** revocation is only effective once the tombstone reaches each member node. A node that has not yet replicated it keeps admitting the former member until it does. This is the same consistency model (last-write-wins) already used for ordinary grant revocation.
- **No data recall:** a former member keeps whatever was already replicated to its disk. The guarantee is "no further updates", not erasure. If you need a byte-level break, rotate the content (publish new record/file versions).

### Audit Log

**Private Sites → Audit Log** is a live table of membership events and refusals: handshakes, resumes, enrollment/revocation, admin actions, and every rejected non-member or plaintext probe (which also costs the offending address reputation). It searches and filters by site, event, visitor, address and date, auto-refreshes every few seconds, and supports reload, bulk-delete and clear-all. Opening it from a roster page (the **Audit Log** button on **Ownership**) pre-filters to that site. The log is capped by age and row count and pruned automatically.

### Link Discretion (optional)

Advanced Client Settings include **`announce_private_sites`** (on by default): announce private sites to the trackers and the self site peer list. Disable to shrink the discoverability surface (slower reconnects) — your node then consumes but is not found on the tracker plane. Tor/onion peer addresses are fully supported.

## How It Works — More Technical

**Roster from grants.** Each hosting client evaluates membership identically:

```
member(site) = { site_id }        — the owner identity
             ∪ site_Admin_Signers — from the signed Site Definition
             ∪ { grantee of a live grant record on this site }
```

Grant records are ordinary signed visitor records (`_sn_is_grant_record`, `_sn_grantee_visitor_id`); "live" means the row is not soft-deleted. Because replication and last-write-wins conflict resolution already exist for records, membership is dynamic by construction — no epochs, no watermarks, no extra state, nothing to rotate. `isAdmitted(site_id, visitor_id)` is the single fail-closed predicate asked at every gate.

**SNSEC channel.** All peer-to-peer HTTP for a private site rides a dedicated v2 API: `snsec_handshake`, `snsec_resume`, `snsec_tunnel`.

- The handshake is one HTTP exchange: the requester presents its ML-DSA-65 identity (verification key bound to `visitor_id`, signed transcript) plus a fresh **X-Wing** key-encapsulation public key (hybrid post-quantum ML-KEM-768 + X25519). The responder verifies the signature and key/ID binding, checks **`isAdmitted` against its own current roster — this is the security boundary** — and encapsulates a shared secret to the requester's *ephemeral* key. From the transcript, both derive XChaCha20-Poly1305 session keys (HKDF-SHA256). No member ever holds static encryption keys, and there is no PKI.
- The **tunnel** carries all existing endpoints (gossip receive, replication feeds, crowd queries, data retrieval, uploads, hosting probes) encrypted inside one AEAD-wrapped POST. Every request inside a live session **re-checks the roster**, so a revocation kills an active session on its next request. Responses are always ciphertext; a plaintext response is treated as a forgery.
- **Resumption** with short-lived tickets (15 min, rotated on every use) amortizes the post-quantum work across gossip churn; sessions live at most an hour.
- **Mutual binding:** a client only trusts a responder once its own roster view confirms the responder is a member. A brand-new member whose grants have not synced yet keeps an *unbound* session restricted to membership-repair endpoints (feeds and data retrieval) — enough to pull its grant, never enough to read site content it shouldn't; every record is still signature-verified. Once roster state exists, binding is enforced on every handshake and resume — never sticky.

**Enforcement matrix.** On v1 (plaintext) endpoints a private site answers `403 snsec_required` to data surfaces and uniform `404` to existence probes (`check_hashes_hosting_state` etc. refuse to confirm the site exists to strangers). Chunk requests for objects tagged to a private site are refused on plaintext probes (anti-fishing). Uploads need both the existing signed justification **and** admission via the tunnel. Gossip, queries, feeds, retrievals and relays for private sites flow exclusively through authenticated sessions. The `is_private` flag is always re-derived from the **newest signed Site Definition**, so a replayed older definition can never switch enforcement off — and only the owner can author the definition at all (its key must hash to the site_id).

**Storage boundaries.** On a *member's* node data is stored plaintext, like any other site — members are trusted endpoints, and there is deliberately no group key to hide those copies behind. What leaves the membership boundary (the wire, trackers, IPFS) is either inside SNSEC or, for IPFS, never sent: private-site content is never published to IPFS and is not shared from the public chunk pool by hash-fishing. A file that genuinely also lives on a public site stays retrievable via its public reference.

**Peer preference.** Successful SNSEC handshakes — from both sides — stamp `member_verified_at` on the peer record, so outbound dials prefer *proven* member hosts over raw tracker candidates. A stranger holding the complete host map still receives refusals from every byte: discovered addresses are candidates, not credentials.

**Costs and limits.** Public sites are entirely unchanged. Known, accepted boundaries: membership lists are visible to members (they hold the grants); announced hosts are publicly mappable unless you enable link discretion; revoked members keep their old local copies; browsing a private site requires a member's own Client (there is no browser gateway for guests yet).
