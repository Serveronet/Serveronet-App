<?php

namespace App\Models;

class VisitorRecordEnvelope
{
    public function __construct($envelope)
    {
        $envelope = (object) $envelope;
        $this->record_json = $envelope->record_json ?? $envelope->_sn_record_json;
        $this->signature = $envelope->signature ?? $envelope->_sn_signature;
        $this->signer_verification_key_base64 = $envelope->signer_verification_key_base64 
            ?? $envelope->_sn_signer_verification_key_base64;
        $this->grant_record = $envelope->grant_record ?? null;

        $record = is_string($this->record_json) ? json_decode($this->record_json) : null;
        $this->site_id = is_object($record) ? ($record->_sn_site_id ?? $record->site_id ?? null) : null;
    }

    public $record_json;

    public $signature;

    public $signer_verification_key_base64;

    public $grant_record;

    public $site_id;
}
