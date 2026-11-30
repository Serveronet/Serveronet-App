<?php

namespace App\Console\Commands;

use App\Services\PQCryptoService;
use Illuminate\Console\Command;

/* Offline identity minting: a member generates their seed and hands the visitor_id
 * to the site admin, who grants them membership. No network. */
class GenerateIdentity extends Command
{
    protected $signature = 'sn:gen-identity {--out= : Write the JSON to this file instead of stdout}';

    protected $description = 'Create a new member identity locally (seed + visitor_id + verification key). No network.';

    public function handle(): int
    {
        $pq = new PQCryptoService;
        $keySet = $pq->genKeySet();

        $payload = [
            /* show secret exactly once */
            'seed_base64' => $keySet->base64_seed,
            'visitor_id' => $keySet->hashed_id,
            'verification_key_base64' => $keySet->verification_key_base64,
            'note' => 'Keep seed_base64 secret. Hand only the visitor_id to the site admin; a grant record makes you a member.',
        ];

        $out = $this->option('out');
        if ($out) {
            file_put_contents($out, json_encode($payload, JSON_PRETTY_PRINT));
            $this->info('Written to '.$out.' — store it securely and keep it out of the site folder.');
        } else {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT));
        }
        $this->warn('visitor_id (share with admin): '.$keySet->hashed_id);

        return self::SUCCESS;
    }
}
