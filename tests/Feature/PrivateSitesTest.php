<?php

use App\Dicts\MessageTypes;
use App\Http\Consts;
use App\Models\CachedResource;
use App\Models\P2pMessage;
use App\Models\Site;
use App\Models\SiteDefinition;
use App\Models\SitePeer;
use App\Models\SnsecPeerSession;
use App\Models\SnsecSession;
use App\Models\Visitor;
use App\Models\VisitorRecord;
use App\Services\AuditService;
use App\Services\MembershipService;
use App\Services\PQCryptoService;
use App\Services\PermissionService;
use App\Services\RosterStore;
use App\Support\SNSEC\Aead;
use App\Support\SNSEC\KeySchedule;
use App\Support\SNSEC\SnsecClient;
use App\Support\SNSEC\SnsecWire;
use Illuminate\Support\Str;
use ParagonIE\PQCrypto\Compat;

use Illuminate\Foundation\Testing\DatabaseTransactions;

uses(DatabaseTransactions::class);

/* Private Sites Lite: grant-derived roster admission + SNSEC transport. */

function privIdentity(): stdClass
{
    $pq = new PQCryptoService;
    $keySet = $pq->genKeySet();

    return (object) [
        'seed' => $keySet->seed,
        'hashed_id' => $keySet->hashed_id,
        'verification_key_base64' => $keySet->verification_key_base64,
    ];
}

function privSiteWithAdmins(bool $private = true): array
{
    $owner = privIdentity();
    $admin = privIdentity();

    $site = new Site;
    $site->site_id = $owner->hashed_id;
    $site->title = 'Private Test Site';
    $site->is_private = $private ? 1 : 0;
    $site->is_to_be_hosted = 1;
    $site->is_hosted = 1;
    $site->encrypted_seed = encrypt($owner->seed);
    $site->save();

    $admins = [$owner->hashed_id, $admin->hashed_id];
    $config = (object) [
        '_sn_site_id' => $owner->hashed_id,
        'site_Admin_Signers' => implode(': ', $admins),
        'site_Is_Private' => $private,
    ];

    $sd = new SiteDefinition;
    $sd->site_id = $site->site_id;
    $sd->title = $site->title;
    $sd->description = '';
    $sd->entity_created = now()->format(Consts::visitorDataDateIdFormat);
    $sd->download_state = 'downloaded';
    $sd->files_count = 1;
    $sd->files_size = 1;
    $sd->site_config_json = json_encode($config);
    $sd->file_listing_json = json_encode([['res_id' => 'index.html', 'sha256' => str_repeat('a', 64), 'file_size' => 1, 'chunks_json' => json_encode([])]]);
    $sd->signer_verification_key_base64 = $owner->verification_key_base64;
    $sd->record_json = '{}';
    $sd->signature = 'bad';
    $sd->save();

    return [$site, $owner, $admin];
}

function privMemberVisitor(object $identity): Visitor
{
    $visitor = new Visitor;
    $visitor->password = '';
    $visitor->visitor_id = $identity->hashed_id;
    $visitor->verification_key_base64 = $identity->verification_key_base64;
    $visitor->encrypted_seed = encrypt($identity->seed);
    $visitor->save();

    return $visitor;
}

/* ---------- primitives ---------- */

test('AEAD seals, opens and detects tampering', function () {
    expect(Aead::usable())->toBeTrue();

    $key = Aead::generateKey();
    $sealed = Aead::seal($key, 'hello', 'aad-context');

    expect(Aead::open($key, $sealed, 'aad-context'))->toBe('hello')
        ->and(Aead::open($key, $sealed, 'other-context'))->toBeNull();

    $tampered = $sealed;
    $tampered[30] = chr(ord($tampered[30]) ^ 0x01);
    expect(Aead::open($key, $tampered, 'aad-context'))->toBeNull();

    $wrongKey = Aead::generateKey();
    expect(Aead::open($wrongKey, $sealed, 'aad-context'))->toBeNull();
});

test('KeySchedule derives distinct deterministic keys bound to transcript and site', function () {
    $ss = random_bytes(32);
    $t1 = KeySchedule::transcript(Consts::snsecProto, 'site1', 'v1', 'n1', 'k1');
    $t2 = KeySchedule::transcript(Consts::snsecProto, 'site1', 'v1', 'n1', 'k2');

    $k1 = KeySchedule::sessionKeys($ss, $t1, 'site1');
    $k2 = KeySchedule::sessionKeys($ss, $t2, 'site1');

    expect(strlen($k1['c2s']))->toBe(32)
        ->and($k1['c2s'])->not->toBe($k2['c2s'])
        ->and($k1['c2s'])->not->toBe($k1['s2c'])
        ->and(KeySchedule::sessionKeys($ss, $t1, 'site1'))->toBe($k1)
        ->and(KeySchedule::sessionKeys($ss, $t1, 'site2'))->not->toBe($k1);
});

test('X-Wing ephemeral KEM roundtrip is deterministic only per ciphertext', function () {
    [$dk, $ek] = Compat::xwing_keygen();

    $pq = new PQCryptoService;
    $enc = $pq->kemEncapsulateTo($ek->bytes());
    expect(strlen($enc['shared_key']))->toBe(32)
        ->and($pq->kemDecapsulate($dk->bytes(), $enc['ciphertext']))->toBe($enc['shared_key']);

    $enc2 = $pq->kemEncapsulateTo($ek->bytes());
    expect($enc2['ciphertext'])->not->toBe($enc['ciphertext']);

    /* decapsulation under a wrong key must not yield the same secret */
    [$dk2] = Compat::xwing_keygen();
    expect($pq->kemDecapsulate($dk2->bytes(), $enc['ciphertext']))->not->toBe($enc['shared_key']);
});

/* ---------- roster from grants ---------- */

test('roster is derived from grant records, owner and admins are members implicitly', function () {
    [$site, $owner, $admin] = privSiteWithAdmins();

    expect(RosterStore::isMember($site->site_id, $owner->hashed_id))->toBeTrue();
    expect(RosterStore::isMember($site->site_id, $admin->hashed_id))->toBeTrue();

    $stranger = privIdentity();
    expect(RosterStore::isMember($site->site_id, $stranger->hashed_id))->toBeFalse();

    /* a live grant record admits its grantee */
    $member = privIdentity();
    $grant = new VisitorRecord;
    $grant->entity_id = now()->format(Consts::visitorDataDateIdFormat).'_'.$admin->hashed_id;
    $grant->site_id = $site->site_id;
    $grant->table = MembershipService::MEMBERSHIP_TABLE;
    $grant->visitor_id = $admin->hashed_id;
    $grant->signer = $admin->hashed_id;
    $grant->signer_verification_key_base64 = $admin->verification_key_base64;
    $grant->is_grant_record = true;
    $grant->grantee_visitor_id = $member->hashed_id;
    $grant->record_json = '{}';
    $grant->signature = 'x';
    $grant->entity_created = $grant->entity_updated = now()->format(Consts::visitorDataDateIdFormat);
    $grant->save();

    expect(RosterStore::isMember($site->site_id, $member->hashed_id))->toBeTrue();
    expect(MembershipService::isAdmitted($site->site_id, $member->hashed_id))->toBeTrue();
    expect(in_array($member->hashed_id, RosterStore::memberIds($site->site_id), true))->toBeTrue();
});

test('revocation is a tombstoned grant: soft-deleted grants no longer admit', function () {
    [$site, $owner, $admin] = privSiteWithAdmins();
    $member = privIdentity();

    $result = MembershipService::publishMembershipGrant($site, $site, $member->hashed_id);
    expect($result['success'])->toBeTrue();
    expect(MembershipService::isAdmitted($site->site_id, $member->hashed_id))->toBeTrue();

    $revoke = MembershipService::revokeMembership($site, $site, $member->hashed_id);
    expect($revoke['success'])->toBeTrue();
    expect($revoke['tombstones'])->toBe(1);

    expect(MembershipService::isAdmitted($site->site_id, $member->hashed_id))->toBeFalse();

    /* the tombstone rides replication as a visitor_record message */
    $msgs = P2pMessage::where('site_id', $site->site_id)->where('type', MessageTypes::visitor_record)->get();
    expect(count($msgs))->toBeGreaterThanOrEqual(2);
});

test('membership grants are admin-gated and never grant table write rights by default', function () {
    [$site, $owner, $admin] = privSiteWithAdmins();
    $member = privMemberVisitor(privIdentity());
    $adminVisitor = privMemberVisitor($admin);

    $strangerVisitor = privMemberVisitor(privIdentity());

    $rejected = MembershipService::publishMembershipGrant($site, $strangerVisitor, $member->visitor_id);
    expect($rejected['success'])->toBeFalse();

    $good = MembershipService::publishMembershipGrant($site, $adminVisitor, $member->visitor_id);
    expect($good['success'])->toBeTrue();

    /* the sentinel-table grant does not authorize posts to the real tables */
    $siteConfig = (new \App\Services\SiteConfigService)->getSiteConfig($site);
    $rights = PermissionService::hasSignerRightsToTable($member->visitor_id, 'posts', $siteConfig);
    expect($member->verification_key_base64)->not->toBeNull();
    expect($rights->can_post_to_table ?? false)->toBeFalse();

    /* but it does admit them to the private site */
    expect(MembershipService::isAdmitted($site->site_id, $member->visitor_id))->toBeTrue();
});

test('isAdmitted is fail-closed for public and unknown sites', function () {
    [$site, $owner] = privSiteWithAdmins(private: false);
    expect(MembershipService::isAdmitted($site->site_id, $owner->hashed_id))->toBeFalse();
    expect(MembershipService::isAdmitted(Str::random(26), $owner->hashed_id))->toBeFalse();
    expect(MembershipService::isAdmitted($site->site_id, 'garbage'))->toBeFalse();
});

test('publishMembershipGrant rejects invalid grantee ids', function () {
    [$site] = privSiteWithAdmins();
    expect(MembershipService::publishMembershipGrant($site, $site, 'not-an-id')['success'])->toBeFalse();
});

test('is_private flag follows the NEWEST definition, never the last-ingested one', function () {
    [$site, $owner] = privSiteWithAdmins();

    $newer = new SiteDefinition;
    $newer->site_id = $site->site_id;
    $newer->title = 'Private Test Site';
    $newer->description = '';
    $newer->entity_created = now()->addMinute()->format(Consts::visitorDataDateIdFormat);
    $newer->download_state = 'downloaded';
    $newer->files_count = 1;
    $newer->files_size = 1;
    $newer->site_config_json = json_encode(['_sn_site_id' => $site->site_id, 'site_Is_Private' => true]);
    $newer->file_listing_json = '[]';
    $newer->signer_verification_key_base64 = $owner->verification_key_base64;
    $newer->record_json = '{}';
    $newer->signature = 'x';
    $newer->save();

    /* an OLDER public version arrives last (replay/out-of-order) */
    $older = new SiteDefinition;
    $older->site_id = $site->site_id;
    $older->title = 'Public Earlier';
    $older->description = '';
    $older->entity_created = now()->subMinute()->format(Consts::visitorDataDateIdFormat);
    $older->download_state = 'downloaded';
    $older->files_count = 1;
    $older->files_size = 1;
    $older->site_config_json = json_encode(['_sn_site_id' => $site->site_id, 'site_Is_Private' => false]);
    $older->file_listing_json = '[]';
    $older->signer_verification_key_base64 = $owner->verification_key_base64;
    $older->record_json = '{}';
    $older->signature = 'x';
    $older->save();

    \App\Services\P2pReplicationService::refreshIsPrivateFlag($site->site_id);
    expect((bool) Site::whereSiteId($site->site_id)->value('is_private'))->toBeTrue();
});

/* ---------- handshake ---------- */

test('handshake admits a member and rejects everyone else', function () {
    [$site, $owner] = privSiteWithAdmins();

    $member = privIdentity();
    MembershipService::publishMembershipGrant($site, $site, $member->hashed_id);

    $wire = array_diff_key(liteHandshake($site, $member), ['_eph_dk' => '', '_transcript_a' => '']);
    $body = $this->postJson('/p2p_api/v2/snsec_handshake', ['handshake_json' => json_encode($wire)])->json();
    expect($body['status'])->toBe('ok')->and($body['proto'])->toBe(Consts::snsecProto);

    $session = SnsecSession::where('site_id', $site->site_id)->latest('id')->first();
    expect($session)->not->toBeNull()->and($session->peer_visitor_id)->toBe($member->hashed_id);

    /* verified member markers land on the site peer row */
    $sitePeer = SitePeer::whereSiteId($site->site_id)->where('member_visitor_id', $member->hashed_id)->first();
    expect($sitePeer)->not->toBeNull()->and((bool) $sitePeer->member_verified_at)->toBeTrue();

    /* outsider refusal is uniform */
    $stranger = privIdentity();
    $this->postJson('/p2p_api/v2/snsec_handshake',
        ['handshake_json' => json_encode(liteHandshakeRawWire($site, $stranger))])
        ->assertStatus(403)->assertJsonPath('reason', 'not_member');

    /* unknown site answers identically */
    $ghost = privIdentity();
    $this->postJson('/p2p_api/v2/snsec_handshake',
        ['handshake_json' => json_encode(array_diff_key(liteHandshakeRaw($ghost->hashed_id, $ghost), ['_eph_dk' => '', '_transcript_a' => '']))])
        ->assertStatus(403)->assertJsonPath('reason', 'not_member');


    /* tampered signature */
    $bad = liteHandshakeRawWire($site, $member);
    $bad['sig_a_b64'] = base64_decode($bad['sig_a_b64'], true);
    $bad['sig_a_b64'][10] = chr(ord($bad['sig_a_b64'][10]) ^ 0x01);
    $bad['sig_a_b64'] = base64_encode($bad['sig_a_b64']);
    $this->postJson('/p2p_api/v2/snsec_handshake', ['handshake_json' => json_encode($bad)])
        ->assertStatus(403)->assertJsonPath('reason', 'snsec_error');

    /* vk/id mismatch */
    $spoof = liteHandshakeRawWire($site, $member);
    $spoof['visitor_id'] = privIdentity()->hashed_id;
    $spoof['sig_a_b64'] = base64_encode(Compat::mldsa65_sign($member->seed,
        KeySchedule::transcript(Consts::snsecProto, $site->site_id, $spoof['visitor_id'],
            $spoof['nonce_a_b64'], $spoof['kem_pub_eph_b64']))->bytes());
    $this->postJson('/p2p_api/v2/snsec_handshake', ['handshake_json' => json_encode($spoof)])
        ->assertStatus(403);
});

test('resume works and revocation refuses the former member', function () {
    [$site, $owner] = privSiteWithAdmins();
    $member = privIdentity();
    MembershipService::publishMembershipGrant($site, $site, $member->hashed_id);

    $body = $this->postJson('/p2p_api/v2/snsec_handshake',
        ['handshake_json' => json_encode(array_diff_key(liteHandshake($site, $member), ['_eph_dk' => '', '_transcript_a' => '']))])->json();
    $session = SnsecSession::where('session_id', $body['session_id'])->first();

    $nonceA = base64_encode(random_bytes(24));
    $transcriptR = KeySchedule::transcript('snsec-r', $site->site_id, $member->hashed_id, $session->ticket_id, $nonceA);
    $sigR = base64_encode(Compat::mldsa65_sign($member->seed, $transcriptR)->bytes());

    $resumed = $this->postJson('/p2p_api/v2/snsec_resume', ['resume_json' => json_encode([
        'proto' => Consts::snsecProto,
        'site_id' => $site->site_id,
        'ticket_id' => $session->ticket_id,
        'nonce_a_b64' => $nonceA,
        'sig_a_b64' => $sigR,
    ])    ])->assertStatus(200)->assertJsonPath('status', 'ok');
    expect(SnsecSession::where('session_id', $resumed->json('session_id'))->value('is_resumed'))->toBe(1);

    /* ticket rotated: the old ticket is refused now */
    $this->postJson('/p2p_api/v2/snsec_resume', ['resume_json' => json_encode([
        'proto' => Consts::snsecProto, 'site_id' => $site->site_id, 'ticket_id' => $session->ticket_id,
        'nonce_a_b64' => $nonceA, 'sig_a_b64' => $sigR,
    ])])->assertStatus(403);

    /* ticket older than its own TTL is refused even while the session row lives */
    SnsecSession::where('ticket_id', $resumed->json('ticket_id'))
        ->update(['ticket_issued_at' => now()->subSeconds(Consts::snsecTicketTtlSeconds + 10)]);
    $nonceA3 = base64_encode(random_bytes(24));
    $transcriptR3 = KeySchedule::transcript('snsec-r', $site->site_id, $member->hashed_id, $resumed->json('ticket_id'), $nonceA3);
    $sigR3 = base64_encode(Compat::mldsa65_sign($member->seed, $transcriptR3)->bytes());
    $this->postJson('/p2p_api/v2/snsec_resume', ['resume_json' => json_encode([
        'proto' => Consts::snsecProto, 'site_id' => $site->site_id, 'ticket_id' => $resumed->json('ticket_id'),
        'nonce_a_b64' => $nonceA3, 'sig_a_b64' => $sigR3,
    ])])->assertStatus(403);
    SnsecSession::where('ticket_id', $resumed->json('ticket_id'))->update(['ticket_issued_at' => now()]);

    /* revoke → next resume refuses */
    MembershipService::revokeMembership($site, $site, $member->hashed_id);

    $nonceA2 = base64_encode(random_bytes(24));
    $transcriptR2 = KeySchedule::transcript('snsec-r', $site->site_id, $member->hashed_id, $resumed->json('ticket_id'), $nonceA2);
    $sigR2 = base64_encode(Compat::mldsa65_sign($member->seed, $transcriptR2)->bytes());
    $this->postJson('/p2p_api/v2/snsec_resume', ['resume_json' => json_encode([
        'proto' => Consts::snsecProto, 'site_id' => $site->site_id, 'ticket_id' => $resumed->json('ticket_id'),
        'nonce_a_b64' => $nonceA2, 'sig_a_b64' => $sigR2,
    ])])->assertStatus(403)->assertJsonPath('reason', 'not_member');
});

test('member-verified marking seeds peers from either side of a handshake', function () {
    [$site, $owner] = privSiteWithAdmins();
    $member = privIdentity();

    /* absent row: created with provenance 'snsec' and full stamps */
    SitePeer::noteMemberVerified($site->site_id, 'http://5.5.5.5:15080', $member->hashed_id);
    $created = SitePeer::where(['site_id' => $site->site_id, 'client_address' => 'http://5.5.5.5:15080/'])->first();
    expect($created)->not->toBeNull()
        ->and($created->source)->toBe('snsec')
        ->and($created->member_visitor_id)->toBe($member->hashed_id)
        ->and($created->member_verified_at)->not->toBeNull()
        ->and($created->last_successfully_verified_at)->not->toBeNull();

    /* existing tracker row: provenance kept, member fields refreshed, archive revived */
    $tracked = new SitePeer;
    $tracked->site_id = $site->site_id;
    $tracked->client_address = 'http://6.6.6.6:15080/';
    $tracked->source = 'tracker';
    $tracked->archived_at = now()->subHour();
    $tracked->save();

    SitePeer::noteMemberVerified($site->site_id, 'http://6.6.6.6:15080/', $owner->hashed_id);
    $tracked->refresh();
    expect($tracked->source)->toBe('tracker')
        ->and($tracked->archived_at)->toBeNull()
        ->and($tracked->member_visitor_id)->toBe($owner->hashed_id)
        ->and($tracked->member_verified_at)->not->toBeNull();

    /* self address is never marked (would fabricate a peer from our own endpoint) */
    $self = \App\Http\H::a(config('app.url'));
    SitePeer::noteMemberVerified($site->site_id, $self, $owner->hashed_id);
    expect(SitePeer::where(['site_id' => $site->site_id, 'client_address' => $self])->exists())->toBeFalse();

    /* and the member-preferred mix sees the marked row */
    $marked = SitePeer::whereSiteId($site->site_id)->withoutArchived()->withoutSelf()
        ->whereNotNull('member_verified_at')->orderByDesc('member_verified_at')->get();
    expect($marked->pluck('client_address')->all())
        ->toBe(['http://6.6.6.6:15080/', 'http://5.5.5.5:15080/']);
});

test('client handshake builds locally before any network use', function () {
    [$site, $owner] = privSiteWithAdmins();

    /* Exercises keygen/transcript/signing in SnsecClient::handshake; only the transport
     * may fail here — an undefined variable on this path surfaces as Error, not SnsecException */
    expect(fn () => SnsecClient::call('http://127.0.0.1:9/', $site->site_id, 'echo', [], 1))
        ->toThrow(App\Support\SNSEC\SnsecException::class);
});

/* ---------- tunnel ---------- */

function liteTunnelSession(array $priv): SnsecSession
{
    [$site, $owner] = $priv;
    $member = privIdentity();
    MembershipService::publishMembershipGrant($site, $site, $member->hashed_id);

    $payload = liteHandshake($site, $member);
    $wire = array_diff_key($payload, ['_eph_dk' => '', '_transcript_a' => '']);
    $resp = test()->postJson('/p2p_api/v2/snsec_handshake', ['handshake_json' => json_encode($wire)])->json();

    $pq = new PQCryptoService;
    $ss = $pq->kemDecapsulate($payload['_eph_dk'], base64_decode($resp['kem_ct_b64']));
    $keys = KeySchedule::sessionKeys($ss, $payload['_transcript_a']."\n".$resp['transcript_b'], $site->site_id);

    return SnsecSession::where('session_id', $resp['session_id'])->first();
}

test('tunnel roundtrip; replay, timestamp window and revocation-mid-session are enforced', function () {
    $priv = privSiteWithAdmins();
    [$site] = $priv;
    $session = liteTunnelSession($priv);
    $sid = $session->session_id;
    $c2s = decrypt($session->k_c2s_enc);
    $s2c = decrypt($session->k_s2c_enc);

    $send = function (string $endpoint, array $payload, int $seq, ?int $ts = null) use ($c2s, $sid, $site) {
        $plain = SnsecWire::pad(json_encode([
            'endpoint' => $endpoint, 'site_id' => $site->site_id, 'ts' => $ts ?? time(), 'payload' => $payload,
        ]));
        $ct = Aead::seal($c2s, $plain, SnsecWire::aad($sid, $seq, 'c2s', $site->site_id));

        return test()->postJson('/p2p_api/v2/snsec_tunnel', ['snsec_packet' => SnsecWire::encodePacket($sid, $seq, $ct)]);
    };

    $r = $send('echo', ['payload_echo' => 'hello-private'], 1);
    $r->assertStatus(200);
    $respPacket = SnsecWire::decodePacket($r->json('snsec_packet'));
    $plain = Aead::open($s2c, $respPacket['ct'], SnsecWire::aad($sid, $respPacket['seq'], 's2c', $site->site_id));
    $inner = json_decode(SnsecWire::unpad($plain), true);
    expect($inner['data'])->toBe('hello-private')->and($inner['success'])->toBeTrue();

    /* replay — classification rides 'reason' (client retry vocabulary) */
    $send('echo', [], 1)->assertStatus(403)->assertJsonPath('reason', 'replay');

    /* stale ts */
    $send('echo', [], 3, time() - Consts::snsecTimestampWindowSeconds - 100)->assertStatus(403);

    /* revoked between requests: next request in the live session dies */
    MembershipService::revokeMembership($site, $site, $session->peer_visitor_id);
    $send('echo', [], 4)->assertStatus(403);
    expect(SnsecSession::where('session_id', $sid)->exists())->toBeFalse();
});

test('tunnel refuses payloads bound to a foreign site', function () {
    $priv = privSiteWithAdmins();
    [$site] = $priv;
    $session = liteTunnelSession($priv);
    $sid = $session->session_id;
    $c2s = decrypt($session->k_c2s_enc);

    /* transport level: inner envelope bound to a foreign site */
    $foreign = privIdentity();
    $plain = SnsecWire::pad(json_encode([
        'endpoint' => 'receive_message_visitor_record', 'site_id' => $foreign->hashed_id, 'ts' => time(), 'payload' => [],
    ]));
    $ct = Aead::seal($c2s, $plain, SnsecWire::aad($sid, 1, 'c2s', $site->site_id));

    test()->postJson('/p2p_api/v2/snsec_tunnel', ['snsec_packet' => SnsecWire::encodePacket($sid, 1, $ct)])
        ->assertStatus(403)->assertJsonPath('snsec_error', 'site_mismatch');

    /* controller level: valid inner, but the gossiped message itself is foreign */
    $plain2 = SnsecWire::pad(json_encode([
        'endpoint' => 'receive_message_visitor_record', 'site_id' => $site->site_id, 'ts' => time(),
        'payload' => ['message_json' => json_encode([
            'message_id' => Str::random(10), 'type' => 'visitor_record', 'site_id' => $foreign->hashed_id,
            'json_payload' => '{}', 'sender_address' => 'http://1.2.3.4:5678/', 'priority' => 10,
        ])],
    ]));
    $ct2 = Aead::seal($c2s, $plain2, SnsecWire::aad($sid, 2, 'c2s', $site->site_id));

    $r = test()->postJson('/p2p_api/v2/snsec_tunnel', ['snsec_packet' => SnsecWire::encodePacket($sid, 2, $ct2)]);
    $r->assertStatus(200);
    $respPacket = SnsecWire::decodePacket($r->json('snsec_packet'));
    $inner = json_decode(SnsecWire::unpad(Aead::open(decrypt($session->k_s2c_enc), $respPacket['ct'],
        SnsecWire::aad($sid, $respPacket['seq'], 's2c', $site->site_id))), true);
    expect($inner['success'])->toBeFalse()->and($inner['message'])->toBe('site_mismatch');
});

test('plaintext tunnel responses are rejected by the client-side gate', function () {
    $row = new SnsecPeerSession();
    $row->forceFill([
        'peer_address' => 'http://1.2.3.4:1234', 'site_id' => 's', 'session_id' => 'sid1',
        'k_send_enc' => encrypt($k1 = Aead::generateKey()),
        'k_recv_enc' => encrypt($k2 = Aead::generateKey()),
    ])->save();

    expect(fn () => SnsecClient::decodeTunnelResponse($row, ['success' => true, 'data' => []], 1))
        ->toThrow(App\Support\SNSEC\SnsecException::class);

    $ct = Aead::seal($k2, json_encode(['success' => true]), SnsecWire::aad('sid1', 1, 's2c', 's'));
    $decoded = SnsecClient::decodeTunnelResponse($row, ['snsec_packet' => SnsecWire::encodePacket('sid1', 1, $ct)], 1);
    expect($decoded['success'])->toBeTrue();
});

test('responder binding evaluates the roster; tombstoned grants keep it informed', function () {
    [$site, $owner, $admin] = privSiteWithAdmins();
    $member = privIdentity();
    MembershipService::publishMembershipGrant($site, $site, $member->hashed_id);

    expect(SnsecClient::responderBindsToRoster($site->site_id, $owner->hashed_id))->toBeTrue();
    expect(SnsecClient::responderBindsToRoster($site->site_id, $member->hashed_id))->toBeTrue();

    /* a valid identity that is not in the roster must fail once grants are known */
    $stranger = privIdentity();
    expect(SnsecClient::responderBindsToRoster($site->site_id, $stranger->hashed_id))->toBeFalse();

    /* all grants revoked: tombstones keep hasGrantKnowledge true → binding still fails closed */
    MembershipService::revokeMembership($site, $site, $member->hashed_id);
    expect(RosterStore::hasGrantKnowledge($site->site_id))->toBeTrue();
    expect(SnsecClient::responderBindsToRoster($site->site_id, $member->hashed_id))->toBeFalse();

    /* a null responder never binds */
    expect(SnsecClient::responderBindsToRoster($site->site_id, null))->toBeFalse();
});

test('unbound bootstrap sessions are restricted to membership-repair endpoints', function () {
    $row = new SnsecPeerSession;
    $row->forceFill([
        'peer_address' => 'http://1.2.3.4:1234/', 'site_id' => str_repeat('a', 52),
        'session_id' => 'sid-bootstrap', 'responder_roster_bound' => false,
        'k_send_enc' => encrypt(Aead::generateKey()), 'k_recv_enc' => encrypt(Aead::generateKey()),
        'expires_at' => now()->addMinute(),
    ])->save();

    /* full-data endpoint on an unbound session must be refused before any network use */
    try {
        SnsecClient::call('http://1.2.3.4:1234', $row->site_id, 'resource_upload_endpoint', [], 2);
        $this->fail('expected roster_unbound');
    } catch (App\Support\SNSEC\SnsecException $e) {
        expect($e->reason)->toBe('roster_unbound');
    }
});

test('record envelope DTOs expose the declared site id for guards and tagging', function () {
    $site = (object) ['site_id' => str_repeat('b', 52)];
    $envelope = new \App\Models\SiteDefinitionEnvelope([
        'record_json' => json_encode(['_sn_site_id' => $site->site_id, 'title' => 'x']),
        'signature' => 'y',
        'signer_verification_key_base64' => 'z',
    ]);
    expect($envelope->site_id)->toBe($site->site_id);

    $broken = new \App\Models\VisitorRecordEnvelope([
        'record_json' => 'not json', 'signature' => 'y', 'signer_verification_key_base64' => 'z',
    ]);
    expect($broken->site_id)->toBeNull();
});

/* ---------- v1 enforcement ---------- */

test('v1 surfaces refuse private site traffic per enforcement matrix', function () {
    [$site] = privSiteWithAdmins();

    $messageJson = json_encode([
        'message_id' => Str::random(10),
        'type' => 'visitor_record',
        'site_id' => $site->site_id,
        'json_payload' => json_encode([]),
        'sender_address' => 'http://1.2.3.4:5678/',
        'priority' => 10,
    ]);

    $this->postJson('/p2p_api/v1/receive_message_endpoint_visitor_record', ['message_json' => $messageJson])
        ->assertStatus(403)->assertJson(['message' => 'snsec_required']);

    $this->postJson('/p2p_api/v1/request_data_endpoint', ['site_id' => $site->site_id, 'action_type' => 'retrieve_site_definition'])
        ->assertStatus(403);

    $this->postJson('/p2p_api/v1/request_modified_between_dates', [
        'site_id' => $site->site_id, 'data_type' => 'visitor_records',
        'from' => now()->subDay()->toDateTimeString(), 'to' => now()->addDay()->toDateTimeString(),
    ])->assertStatus(403);

    $this->postJson('/p2p_api/v1/check_site_hosting_state', ['site_id' => $site->site_id, 'control' => Str::random(16)])
        ->assertStatus(404);

    $this->postJson('/p2p_api/v1/check_site_hosting_eagerness', ['site_id' => $site->site_id, 'control' => Str::random(16)])
        ->assertStatus(404);

    /* public sites are unaffected: unknown site still answers the eagerness probe normally */
    $unknown = privIdentity()->hashed_id;
    $this->postJson('/p2p_api/v1/check_site_hosting_state', ['site_id' => $unknown, 'control' => Str::random(16)])
        ->assertStatus(200)->assertJsonPath('success', true);
});

test('private-site chunks never answer plaintext probes', function () {
    [$site] = privSiteWithAdmins();

    $bytes = 'private-chunk-bytes-'.Str::random(12);
    $sha256 = hash('sha256', $bytes);
    $cr = new CachedResource;
    $cr->sha256 = $sha256;
    $cr->file_name = Str::random(40);
    $cr->file_size = strlen($bytes);
    $cr->site_id = $site->site_id;
    $cr->save();

    $this->postJson('/p2p_api/v1/request_data_endpoint', [
        'site_id' => privIdentity()->hashed_id, 'action_type' => 'retrieve_resource', 'sha256' => $sha256,
    ])->assertStatus(403);
});

test('private-site chunks are never IPFS-published and rows are site-tagged', function () {
    [$site] = privSiteWithAdmins();

    $contents = 'private-body-'.Str::random(16);
    $saved = (new \App\Services\ChunkService)->saveChunkAndHash($contents, $site->site_id);

    $row = CachedResource::whereSha256($saved['sha256'])->first();
    expect($row->site_id)->toBe($site->site_id)->and($row->ipfs_hash)->toBeNull()
        ->and($saved['ipfs_hash'])->toBeNull();

    /* a public site chunk behaves normally (ipfs publish attempted via service) */
    $public = privSiteWithAdmins(private: false);
    $pubSite = $public[0];
    $savedPub = (new \App\Services\ChunkService)->saveChunkAndHash('public-body-'.Str::random(16), $pubSite->site_id);
    $pubRow = CachedResource::whereSha256($savedPub['sha256'])->first();
    expect($pubRow->site_id)->toBe($pubSite->site_id);
});

test('audit events are recorded for refusals and handshakes', function () {
    [$site] = privSiteWithAdmins();

    $this->postJson('/p2p_api/v1/receive_message_endpoint_site_definition', ['message_json' => json_encode([
        'message_id' => Str::random(10), 'type' => 'site_definition', 'site_id' => $site->site_id,
        'json_payload' => '{}', 'sender_address' => 'http://1.2.3.4:5678/', 'priority' => 10,
    ])])->assertStatus(403);

    $stranger = privIdentity();
    $this->postJson('/p2p_api/v2/snsec_handshake', ['handshake_json' => json_encode(liteHandshakeRawWire($site, $stranger))])
        ->assertStatus(403);

    $v1 = \App\Models\AuditLog::where('site_id', $site->site_id)->where('event', AuditService::EVENT_V1_REFUSAL)->count();
    $nm = \App\Models\AuditLog::where('site_id', $site->site_id)->where('event', AuditService::EVENT_NOT_MEMBER)->count();
    expect($v1)->toBeGreaterThanOrEqual(1)->and($nm)->toBeGreaterThanOrEqual(1);
});

test('membership UI mirrors set-member-identity and can shell unknown sites', function () {
    [$site, $owner] = privSiteWithAdmins(private: false);
    $member = privMemberVisitor(privIdentity());
    $ghostSite = privIdentity()->hashed_id;
    $unguarded = privIdentity()->hashed_id;

    \App\Models\Admin::createDummyAdminForTests();
    $this->actingAs(\App\Models\Admin::first(), 'admin');

    $this->get('/admin/private_sites/membership')->assertOk();
    $this->get('/admin/private_sites/ownership')->assertOk();
    $this->get('/admin/private_audit')->assertOk();
    expect($this->get('/admin/admin_sites')->getContent())->toContain('>Private<');

    /* existing site: hint + private flag (command semantics) */
    $this->post('/admin/private_sites/membership', [
        'site_id' => $site->site_id, 'visitor_id' => $member->visitor_id, 'create_shell' => 0,
    ])->assertRedirect();
    $site->refresh();
    expect($site->snsec_local_member_id)->toBe($member->visitor_id)->and((bool) $site->is_private)->toBeTrue();

    /* unknown site without the shell flag must not create anything */
    $this->post('/admin/private_sites/membership', [
        'site_id' => $unguarded, 'visitor_id' => $member->visitor_id, 'create_shell' => 0,
    ]);
    expect(Site::whereSiteId($unguarded)->exists())->toBeFalse();

    /* unknown site with shell flag: visit-like shell + identity in one step */
    $this->post('/admin/private_sites/membership', [
        'site_id' => $ghostSite, 'visitor_id' => $member->visitor_id, 'create_shell' => 1,
    ]);
    $shell = Site::whereSiteId($ghostSite)->first();
    expect($shell)->not->toBeNull()
        ->and((bool) $shell->is_published)->toBeTrue()
        ->and((bool) $shell->is_private)->toBeTrue()
        ->and($shell->snsec_local_member_id)->toBe($member->visitor_id);

    /* visitor without a local seed is rejected */
    $noSeed = new Visitor;
    $noSeed->password = '';
    $noSeed->visitor_id = privIdentity()->hashed_id;
    $noSeed->verification_key_base64 = 'x';
    $noSeed->save();
    $this->post('/admin/private_sites/membership', [
        'site_id' => $site->site_id, 'visitor_id' => $noSeed->visitor_id, 'create_shell' => 0,
    ]);
    expect(Site::whereSiteId($site->site_id)->value('snsec_local_member_id'))->toBe($member->visitor_id);
});

/* ---------- helpers ---------- */

function liteHandshake(Site $site, object $identity): array
{
    return liteHandshakeRaw($site->site_id, $identity);
}

function liteHandshakeRawWire(Site $site, object $identity): array
{
    return array_diff_key(liteHandshakeRaw($site->site_id, $identity), ['_eph_dk' => '', '_transcript_a' => '']);
}

function liteHandshakeRaw(string $site_id, object $identity): array
{
    [$dk, $ek] = Compat::xwing_keygen();
    $nonceAB64 = base64_encode(random_bytes(24));
    $ephB64 = base64_encode($ek->bytes());

    $transcriptA = KeySchedule::transcript(Consts::snsecProto, $site_id, $identity->hashed_id, $nonceAB64, $ephB64);
    $sigA = base64_encode(Compat::mldsa65_sign($identity->seed, $transcriptA)->bytes());

    return [
        'proto' => Consts::snsecProto,
        'site_id' => $site_id,
        'visitor_id' => $identity->hashed_id,
        'vk_b64' => $identity->verification_key_base64,
        'nonce_a_b64' => $nonceAB64,
        'kem_pub_eph_b64' => $ephB64,
        'client_address' => 'http://9.9.9.9:1234/',
        'sig_a_b64' => $sigA,
        '_eph_dk' => $dk->bytes(),
        '_transcript_a' => $transcriptA,
    ];
}
