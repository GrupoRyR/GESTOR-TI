<?php

namespace Tests\Support;

use App\Enums\UserRole;
use App\Mail\Graph\InboundEnvelope;
use App\Mail\Reply\ReplyToken;
use App\Models\Company;
use App\Models\Identity;
use App\Models\TrackedApp;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Builds what the reply processor needs: an app, a person who may comment on it (a user with a
 * valid identity) and an envelope that passes every gate, which a test then breaks one gate at a time.
 */
trait BuildsInboundReplies
{
    private int $replySequence = 0;

    protected function replyApp(string $code = 'APP-24'): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => $code, 'name' => 'Gestor Cartera']);
    }

    /**
     * A user whose identity is on the allow-list (its company has a tenant and the identity carries the same one).
     */
    protected function replyUser(string $email = 'ana@segurex.test', UserRole $role = UserRole::Gerencia): User
    {
        $company = Company::factory()->create(['tenant_id' => fake()->uuid()]);
        $user = User::factory()->create(['role' => $role]);
        Identity::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'tenant_id' => $company->tenant_id,
            'email' => $email,
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides  InboundEnvelope constructor fields
     */
    protected function reply(TrackedApp $app, string $from = 'ana@segurex.test', array $overrides = []): InboundEnvelope
    {
        $n = ++$this->replySequence;

        $fields = array_merge([
            'graphId' => "AAMkAD-$n",
            'internetMessageId' => "<reply-$n@mail.example.test>",
            'subject' => 'RE: Nueva aplicación '.$app->code.' · Gestor Cartera '.ReplyToken::tagFor($app->code, $app->id, $from),
            'fromAddress' => $from,
            'senderAddress' => $from,
            'receivedAt' => CarbonImmutable::parse('2026-11-05 15:00:00', 'UTC')->addSeconds($n),
            'bodyText' => "Gracias, lo reviso hoy.\n\nEl jue, 5 nov 2026 a las 10:00, Tracker <tracker@example.test> escribió:\n> Nueva aplicación registrada",
            'hasAttachments' => false,
            'headers' => ['authentication-results' => ['spf=pass (sender IP is 203.0.113.9) smtp.mailfrom='.$from.'; dkim=pass (signature was verified) header.d='.substr(strrchr($from, '@') ?: '@x', 1).'; dmarc=pass action=none header.from='.substr(strrchr($from, '@') ?: '@x', 1).'; compauth=pass reason=100']],
        ], $overrides);

        // The raw header strings default to the validated addresses; a test overrides them to model an invalid one.
        foreach (['rawFrom' => 'fromAddress', 'rawSender' => 'senderAddress'] as $raw => $address) {
            if (! array_key_exists($raw, $overrides)) {
                $fields[$raw] = $fields[$address];
            }
        }

        return new InboundEnvelope(
            $fields['graphId'],
            $fields['internetMessageId'],
            $fields['subject'],
            $fields['fromAddress'],
            $fields['senderAddress'],
            $fields['receivedAt'],
            $fields['bodyText'],
            $fields['hasAttachments'],
            $fields['headers'],
            $fields['rawFrom'],
            $fields['rawSender'],
        );
    }

    /**
     * The raw Graph item the same reply would arrive as, for tests that go through the reader.
     *
     * @return array<string, mixed>
     */
    protected function graphItem(InboundEnvelope $e): array
    {
        $headers = [];
        foreach ($e->headers as $name => $values) {
            foreach ($values as $value) {
                $headers[] = ['name' => $name, 'value' => $value];
            }
        }

        return [
            'id' => $e->graphId,
            'internetMessageId' => $e->internetMessageId,
            'subject' => $e->subject,
            'from' => ['emailAddress' => ['address' => $e->rawFrom]],
            'sender' => ['emailAddress' => ['address' => $e->rawSender]],
            'receivedDateTime' => $e->receivedAt->utc()->format('Y-m-d\TH:i:s\Z'),
            'body' => ['contentType' => 'text', 'content' => $e->bodyText],
            'hasAttachments' => $e->hasAttachments,
            'internetMessageHeaders' => $headers,
        ];
    }
}
