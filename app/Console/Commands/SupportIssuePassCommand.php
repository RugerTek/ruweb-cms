<?php

namespace App\Console\Commands;

use App\Services\SupportAccess\SupportAccessKeys;
use App\Services\SupportAccess\SupportPassIssuer;
use App\Services\SupportAccess\SupportPassVerifier;
use Illuminate\Console\Command;

/**
 * Issues a support pass as the RuWeb Cloud console would (ES256) and writes a local page that POSTs it to the entry
 * (docs/operations/support-access.md#try-it-locally). Development tool: it refuses unless APP_ENV is local or
 * testing AND RUWEB_SUPPORT_DEV_PRIVATE_KEY holds a P-256 key.
 */
class SupportIssuePassCommand extends Command
{
    protected $signature = 'support:issue-pass
        {email : Operator email (must be of the operator domain, e.g. ana@rugertek.com)}
        {--reason= : Why the operator enters, 10 to 500 characters of plain text (required; the client sees it)}
        {--ticket= : Optional short reference of the request (e.g. TK-1234)}
        {--name= : Operator name shown in the bar and the record (default: the part of the email before @)}
        {--ttl= : Support session length in seconds (60 to 14400; default 7200)}
        {--role=operacion : operacion, gerencia or desarrollo}';

    protected $description = 'Issue a development RügerTek support pass and write a page that posts it (local/testing only)';

    public function handle(SupportAccessKeys $keys): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('support:issue-pass only runs with APP_ENV=local or testing. Real passes are issued by the RuWeb Cloud console.');

            return self::FAILURE;
        }
        $privateKey = $keys->devPrivateKey();
        if ($privateKey === null) {
            $this->error('RUWEB_SUPPORT_DEV_PRIVATE_KEY is missing or is not a P-256 key. Generate a pair with php artisan support:keypair.');

            return self::FAILURE;
        }
        $audience = $keys->audience();
        if ($audience === null) {
            $this->error('APP_URL must be an absolute http(s) URL: it is the audience of the pass.');

            return self::FAILURE;
        }

        $email = strtolower(trim((string) $this->argument('email')));
        $role = (string) $this->option('role');
        if (! in_array($role, SupportPassVerifier::ROLES, true)) {
            $this->error('--role must be one of: '.implode(', ', SupportPassVerifier::ROLES).'.');

            return self::FAILURE;
        }
        $reason = SupportPassVerifier::normalizeReason((string) $this->option('reason'));
        if ($reason === null) {
            $this->error('--reason is required: '.SupportPassVerifier::REASON_MIN.' to '.SupportPassVerifier::REASON_MAX.' characters of plain text, without HTML.');

            return self::FAILURE;
        }
        $ticket = $this->option('ticket');
        if ($ticket !== null && preg_match(SupportPassVerifier::TICKET_PATTERN, (string) $ticket) !== 1) {
            $this->error('--ticket must be a short reference: up to 64 letters, digits and # . _ : / -');

            return self::FAILURE;
        }
        $ttl = $this->option('ttl');
        if ($ttl !== null && (! ctype_digit((string) $ttl) || (int) $ttl < 60 || (int) $ttl > (int) config('cms.support_access.max_session_ttl', 14400))) {
            $this->error('--ttl must be a number of seconds between 60 and '.(int) config('cms.support_access.max_session_ttl', 14400).'.');

            return self::FAILURE;
        }
        $name = trim((string) ($this->option('name') ?: strstr($email, '@', true) ?: $email));

        $publicKey = SupportAccessKeys::parsePublicKey(SupportAccessKeys::publicPemBody($privateKey));
        $trusted = array_map(fn ($key) => openssl_pkey_get_details($key)['key'], $keys->publicKeys());
        if ($publicKey === null || ! in_array(openssl_pkey_get_details($publicKey)['key'], $trusted, true)) {
            $this->warn('The public key of RUWEB_SUPPORT_DEV_PRIVATE_KEY is not in RUWEB_SUPPORT_PUBLIC_KEYS: this site will reject the pass.');
        }

        $pass = SupportPassIssuer::issue($privateKey, $audience, $keys->issuer(), $email, $name, $reason, $role, $ttl === null ? null : (int) $ttl, $ticket === null ? null : (string) $ticket);

        // The site takes the pass only in the body of a POST, as the console sends it: write a local page that posts it.
        $action = rtrim((string) config('app.url'), '/').'/_ruweb/support/enter';
        $page = storage_path('app/support-pass.html');
        file_put_contents($page, self::autoPostPage($action, $pass));
        $this->line('Single-use pass, valid for '.SupportPassIssuer::LIFETIME.' seconds. Open this page in the browser (it posts the pass to '.$action.'):');
        $this->line($page);

        return self::SUCCESS;
    }

    /** A minimal page that POSTs the pass as the console does (`t` in an x-www-form-urlencoded body). */
    public static function autoPostPage(string $action, string $pass): string
    {
        $action = htmlspecialchars($action, ENT_QUOTES);
        $pass = htmlspecialchars($pass, ENT_QUOTES);

        return '<!doctype html><meta charset="utf-8"><meta name="referrer" content="no-referrer"><title>Soporte RügerTek</title>'
            .'<form method="post" action="'.$action.'"><input type="hidden" name="t" value="'.$pass.'"><button type="submit">Continuar</button></form>'
            .'<script>document.forms[0].submit()</script>'."\n";
    }
}
