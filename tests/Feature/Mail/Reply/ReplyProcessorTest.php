<?php

namespace Tests\Feature\Mail\Reply;

use App\Enums\UserRole;
use App\Mail\Graph\InboundEnvelope;
use App\Mail\Reply\ReplyOutcome;
use App\Mail\Reply\ReplyProcessor;
use App\Mail\Reply\ReplyToken;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\InboundMessage;
use App\Models\NotificationRecipient;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\BuildsDatabaseErrors;
use Tests\Support\BuildsInboundReplies;
use Tests\Support\FakesGraph;
use Tests\TestCase;
use Throwable;

/**
 * Every gate of a reply, in order: what is decided, the reason code recorded in the ledger and
 * (always) that no comment was created. Then the happy path and its guarantees.
 */
class ReplyProcessorTest extends TestCase
{
    use BuildsDatabaseErrors;
    use BuildsInboundReplies;
    use FakesGraph;
    use RefreshDatabase;

    private TrackedApp $tracked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureInbox();
        $this->tracked = $this->replyApp();
    }

    private function process(InboundEnvelope $envelope, bool $dryRun = false): ReplyOutcome
    {
        return app(ReplyProcessor::class)->process($envelope, $dryRun);
    }

    private function assertIgnored(string $reason, InboundEnvelope $envelope, ?string $sender = null): void
    {
        $outcome = $this->process($envelope);

        $this->assertSame('ignored', $outcome->outcome, "reason: {$outcome->reason}");
        $this->assertSame($reason, $outcome->reason);
        $this->assertNull($outcome->commentId);
        $this->assertSame(0, Comment::query()->count(), 'An ignored reply must not leave a comment.');

        $row = InboundMessage::query()->sole();
        $this->assertSame('ignored', $row->outcome);
        $this->assertSame($reason, $row->reason);
        $this->assertNull($row->comment_id);
        $this->assertSame($sender, $row->sender);
        $this->assertSame(InboundMessage::normalizeMessageId((string) $envelope->internetMessageId), $row->internet_message_id);
    }

    // --- the happy path --------------------------------------------------------------

    public function test_a_valid_reply_becomes_an_email_comment_of_the_sender(): void
    {
        $user = $this->replyUser();
        $envelope = $this->reply($this->tracked);

        $outcome = $this->process($envelope);

        $comment = Comment::query()->sole();
        $this->assertSame('commented', $outcome->outcome);
        $this->assertNull($outcome->reason);
        $this->assertSame($comment->id, $outcome->commentId);
        $this->assertSame($this->tracked->id, $comment->app_id);
        $this->assertSame($user->id, $comment->user_id);
        $this->assertSame(Comment::KIND_EMAIL, $comment->kind);
        $this->assertSame('Gracias, lo reviso hoy.', $comment->body);
        $this->assertSame(InboundMessage::normalizeMessageId($envelope->internetMessageId), $comment->source_message_id);
    }

    public function test_the_audit_entry_has_the_email_channel_and_the_sender_as_actor(): void
    {
        $user = $this->replyUser();

        $this->process($this->reply($this->tracked));

        $entry = AuditEntry::query()->where('auditable_type', (new Comment)->getMorphClass())->sole();
        $this->assertSame('email', $entry->channel);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('created', $entry->event);
        $this->assertSame('Gracias, lo reviso hoy.', $entry->new_values['body']);
    }

    public function test_the_ledger_records_the_comment_and_never_a_body(): void
    {
        $this->replyUser();
        $envelope = $this->reply($this->tracked, 'ana@segurex.test', ['bodyText' => 'secreto-del-cuerpo-12345']);

        $this->process($envelope);

        $row = InboundMessage::query()->sole();
        $this->assertSame('commented', $row->outcome);
        $this->assertNull($row->reason);
        $this->assertSame(Comment::query()->value('id'), $row->comment_id);
        $this->assertSame('ana@segurex.test', $row->sender);
        $this->assertSame($envelope->graphId, $row->graph_id);
        $this->assertStringNotContainsString('secreto-del-cuerpo-12345', json_encode($row->getAttributes()));
    }

    public function test_a_reply_never_changes_the_app(): void
    {
        $this->replyUser();
        $app = TrackedApp::factory()->create([
            'code' => 'APP-30', 'name' => 'Otra', 'status' => 'en_desarrollo', 'progress' => 40,
            'priority_rank' => 1, 'priority_tier' => 'inmediato', 'owner_name' => 'Ana',
        ]);
        $other = TrackedApp::factory()->create(['code' => 'APP-31', 'priority_rank' => 2]);
        $before = [$app->fresh()->getAttributes(), $other->fresh()->getAttributes(), $this->tracked->fresh()->getAttributes()];
        $this->travel(2)->hours();

        // A body that tries to steer the app: it is only text.
        $body = "status: terminada\nprogress: 100\npriority_rank: 1\nowner: x\nEstado: terminada";
        $this->process($this->reply($app, 'ana@segurex.test', ['bodyText' => $body]));
        $this->process($this->reply($this->tracked, 'ana@segurex.test'));

        $this->assertSame($before[0], $app->fresh()->getAttributes(), 'Every column of the app, updated_at included, is unchanged.');
        $this->assertSame($before[1], $other->fresh()->getAttributes());
        $this->assertSame($before[2], $this->tracked->fresh()->getAttributes());
        $this->assertSame(2, Comment::query()->count());
        $this->assertStringContainsString('progress: 100', Comment::query()->where('app_id', $app->id)->value('body'));
    }

    public function test_html_like_text_is_stored_verbatim_as_text(): void
    {
        $this->replyUser();

        $this->process($this->reply($this->tracked, 'ana@segurex.test', ['bodyText' => '<img src=x onerror=alert(1)> & "ok"']));

        $this->assertSame('<img src=x onerror=alert(1)> & "ok"', Comment::query()->value('body'));
    }

    public function test_a_message_without_a_message_id_is_keyed_by_its_graph_id(): void
    {
        $this->replyUser();

        $outcome = $this->process($this->reply($this->tracked, 'ana@segurex.test', ['internetMessageId' => null, 'graphId' => 'AAMkAD-XyZ']));

        $this->assertSame('commented', $outcome->outcome);
        $this->assertSame('graph:AAMkAD-XyZ', Comment::query()->value('source_message_id'));
        $this->assertSame('duplicate', $this->process($this->reply($this->tracked, 'ana@segurex.test', ['internetMessageId' => null, 'graphId' => 'AAMkAD-XyZ']))->outcome);
    }

    // --- idempotency ----------------------------------------------------------------------

    public function test_the_same_message_twice_gives_one_comment_and_a_duplicate(): void
    {
        $this->replyUser();
        $envelope = $this->reply($this->tracked);

        $first = $this->process($envelope);
        $second = $this->process($envelope);

        $this->assertSame('commented', $first->outcome);
        $this->assertSame('duplicate', $second->outcome);
        $this->assertNull($second->commentId);
        $this->assertSame(1, Comment::query()->count());
        $this->assertSame(1, InboundMessage::query()->count());
        $this->assertSame(1, AuditEntry::query()->where('auditable_type', (new Comment)->getMorphClass())->count());
    }

    public function test_a_duplicate_is_found_whatever_the_case_or_brackets_of_the_message_id(): void
    {
        $this->replyUser();
        $this->process($this->reply($this->tracked, 'ana@segurex.test', ['internetMessageId' => '<ABC@Mail.Example.test>']));

        $outcome = $this->process($this->reply($this->tracked, 'ana@segurex.test', ['internetMessageId' => 'abc@mail.example.test']));

        $this->assertSame('duplicate', $outcome->outcome);
        $this->assertSame(1, Comment::query()->count());
    }

    public function test_a_duplicate_writes_nothing_even_if_the_message_would_now_be_refused(): void
    {
        $this->replyUser();
        $envelope = $this->reply($this->tracked);
        $this->process($envelope);

        $outcome = $this->process($this->reply($this->tracked, 'ana@segurex.test', ['internetMessageId' => $envelope->internetMessageId, 'headers' => []]));

        $this->assertSame('duplicate', $outcome->outcome);
        $this->assertSame(1, InboundMessage::query()->count());
    }

    public function test_a_comment_that_already_exists_for_the_message_is_a_duplicate_and_repairs_the_ledger(): void
    {
        $user = $this->replyUser();
        $envelope = $this->reply($this->tracked);
        $existing = Comment::factory()->create([
            'app_id' => $this->tracked->id, 'user_id' => $user->id, 'kind' => 'email',
            'source_message_id' => InboundMessage::normalizeMessageId($envelope->internetMessageId),
        ]);

        $outcome = $this->process($envelope);

        $this->assertSame('duplicate', $outcome->outcome);
        $this->assertSame(1, Comment::query()->count());
        $row = InboundMessage::query()->sole();
        $this->assertSame('commented', $row->outcome);
        $this->assertSame($existing->id, $row->comment_id);
    }

    public function test_losing_the_race_for_the_ledger_row_rolls_the_comment_back_and_is_a_duplicate(): void
    {
        $this->replyUser();
        InboundMessage::creating(function (InboundMessage $row): void {
            if ($row->outcome === 'commented') {
                throw new UniqueConstraintViolationException('sqlite', 'insert into inbound_messages', [], new PDOException('UNIQUE constraint failed'));
            }
        });

        $outcome = $this->process($this->reply($this->tracked));

        $this->assertSame('duplicate', $outcome->outcome);
        $this->assertSame(0, Comment::query()->count());
        $this->assertSame(0, AuditEntry::query()->where('auditable_type', (new Comment)->getMorphClass())->count(), 'The audit entry rolls back with the comment.');
    }

    // --- gate b: the mailbox itself ------------------------------------------------------------

    public function test_a_message_from_the_service_mailbox_is_ignored_as_self(): void
    {
        $this->replyUser(self::GRAPH_MAILBOX);

        $this->assertIgnored('self', $this->reply($this->tracked, 'Tracker@Example.TEST'), 'tracker@example.test');
    }

    public function test_a_message_whose_sender_header_is_the_mailbox_is_self_too(): void
    {
        $this->replyUser();

        $this->assertIgnored('self', $this->reply($this->tracked, 'ana@segurex.test', ['senderAddress' => self::GRAPH_MAILBOX]), 'ana@segurex.test');
    }

    public function test_a_missing_from_is_never_replaced_by_the_sender(): void
    {
        $this->replyUser();

        $this->assertIgnored('no_sender', $this->reply($this->tracked, 'ana@segurex.test', ['fromAddress' => null, 'rawFrom' => null]));
    }

    public function test_a_from_that_is_not_a_valid_address_is_ignored_even_with_a_valid_sender(): void
    {
        $this->replyUser();
        $envelope = $this->reply($this->tracked, 'ana@segurex.test', ['fromAddress' => null, 'rawFrom' => 'ñandú@evil.example']);

        $this->assertIgnored('no_sender', $envelope);
    }

    public function test_a_sender_header_that_is_not_a_valid_address_is_a_mismatch(): void
    {
        $this->replyUser();

        $this->assertIgnored('sender_mismatch', $this->reply($this->tracked, 'ana@segurex.test', ['senderAddress' => null, 'rawSender' => 'ñandú@evil.example']), 'ana@segurex.test');
    }

    public function test_a_sender_that_equals_the_from_after_normalization_is_accepted(): void
    {
        $this->replyUser();

        $outcome = $this->process($this->reply($this->tracked, 'ana@segurex.test', ['senderAddress' => '  Ana@SEGUREX.test ']));

        $this->assertSame('commented', $outcome->outcome);
    }

    public function test_a_message_without_any_sender_address_is_ignored(): void
    {
        $this->assertIgnored('no_sender', $this->reply($this->tracked, 'ana@segurex.test', ['fromAddress' => null, 'senderAddress' => null]));
    }

    // --- gate c: automatic mail -------------------------------------------------------------------

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function automaticMail(): array
    {
        return [
            'auto-submitted' => [['headers' => ['auto-submitted' => ['auto-replied'], 'authentication-results' => ['dmarc=pass']]]],
            'precedence bulk' => [['headers' => ['precedence' => ['bulk'], 'authentication-results' => ['dmarc=pass']]]],
            'list-id' => [['headers' => ['list-id' => ['<l.example.test>'], 'authentication-results' => ['dmarc=pass']]]],
            'bounce return-path' => [['headers' => ['return-path' => ['<>'], 'authentication-results' => ['dmarc=pass']]]],
            'out of office subject' => [['subject' => 'Out of Office: RE: Nueva aplicación APP-24']],
            'mailer-daemon' => [['fromAddress' => 'mailer-daemon@segurex.test', 'senderAddress' => 'mailer-daemon@segurex.test']],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('automaticMail')]
    public function test_automatic_mail_is_ignored_before_the_token_is_even_read(array $overrides): void
    {
        $this->replyUser();
        $overrides += ['subject' => 'sin etiqueta alguna'];

        $envelope = $this->reply($this->tracked, $overrides['fromAddress'] ?? 'ana@segurex.test', $overrides);

        $this->assertIgnored('auto_reply', $envelope, $envelope->fromAddress);
    }

    // --- gate d: the token -------------------------------------------------------------------------

    public function test_a_subject_without_a_tag_is_ignored(): void
    {
        $this->replyUser();

        $this->assertIgnored('no_token', $this->reply($this->tracked, 'ana@segurex.test', ['subject' => 'RE: Nueva aplicación APP-24']), 'ana@segurex.test');
    }

    public function test_a_tag_for_an_app_that_does_not_exist_is_ignored(): void
    {
        $this->replyUser();
        $subject = 'RE: x '.ReplyToken::tagFor('APP-99', 9999, 'ana@segurex.test');

        $this->assertIgnored('app_not_found', $this->reply($this->tracked, 'ana@segurex.test', ['subject' => $subject]), 'ana@segurex.test');
    }

    public function test_a_tampered_token_is_ignored(): void
    {
        $this->replyUser();
        $subject = 'RE: x [#APP-24-0123456789abcdef]';

        $this->assertIgnored('bad_token', $this->reply($this->tracked, 'ana@segurex.test', ['subject' => $subject]), 'ana@segurex.test');
    }

    public function test_a_valid_token_issued_to_another_address_is_ignored(): void
    {
        $this->replyUser();
        $this->replyUser('bob@segurex.test');
        $tagForBob = ReplyToken::tag($this->tracked, 'bob@segurex.test');

        $this->assertIgnored('bad_token', $this->reply($this->tracked, 'ana@segurex.test', ['subject' => "RE: x $tagForBob"]), 'ana@segurex.test');
    }

    public function test_a_valid_token_of_another_app_is_ignored(): void
    {
        $this->replyUser();
        $other = $this->replyApp('APP-25');
        $subject = 'RE: x [#APP-24-'.ReplyToken::for($other, 'ana@segurex.test').']';

        $this->assertIgnored('bad_token', $this->reply($this->tracked, 'ana@segurex.test', ['subject' => $subject]), 'ana@segurex.test');
    }

    public function test_send_on_behalf_is_not_accepted(): void
    {
        $this->replyUser();

        $this->assertIgnored('sender_mismatch', $this->reply($this->tracked, 'ana@segurex.test', ['senderAddress' => 'secretaria@segurex.test']), 'ana@segurex.test');
    }

    public function test_the_token_is_checked_against_the_address_when_only_one_header_exists(): void
    {
        $this->replyUser();

        $outcome = $this->process($this->reply($this->tracked, 'ana@segurex.test', ['senderAddress' => null]));

        $this->assertSame('commented', $outcome->outcome);
    }

    // --- gate e: authentication ---------------------------------------------------------------------

    public function test_a_message_without_a_passing_verdict_is_ignored_and_logged_with_the_domain_only(): void
    {
        $this->replyUser();
        $logs = $this->captureLogs();

        $this->assertIgnored('auth_failed', $this->reply($this->tracked, 'ana@segurex.test', ['headers' => ['authentication-results' => ['spf=fail; dmarc=fail']]]), 'ana@segurex.test');

        $all = implode("\n", $logs->getArrayCopy());
        $this->assertStringContainsString('warning', $all);
        $this->assertStringContainsString('segurex.test', $all);
        $this->assertStringNotContainsString('ana@', $all);
        $this->assertStringNotContainsString('ana@segurex.test', $all);
    }

    public function test_a_forged_from_without_headers_is_ignored(): void
    {
        $this->replyUser();

        $this->assertIgnored('auth_failed', $this->reply($this->tracked, 'ana@segurex.test', ['headers' => []]), 'ana@segurex.test');
    }

    public function test_internal_mail_is_accepted_without_a_dmarc_verdict(): void
    {
        $this->replyUser();

        $outcome = $this->process($this->reply($this->tracked, 'ana@segurex.test', ['headers' => ['x-ms-exchange-organization-authas' => ['Internal']]]));

        $this->assertSame('commented', $outcome->outcome);
    }

    public function test_a_compauth_pass_alone_is_not_enough(): void
    {
        $this->replyUser();

        $this->assertIgnored('auth_failed', $this->reply($this->tracked, 'ana@segurex.test', ['headers' => ['authentication-results' => ['spf=none; compauth=pass reason=100']]]), 'ana@segurex.test');
    }

    public function test_a_dmarc_pass_for_another_domain_than_the_from_is_refused(): void
    {
        $this->replyUser();
        $headers = ['authentication-results' => ['spf=pass; dmarc=pass action=none header.from=evil.example']];

        $this->assertIgnored('auth_failed', $this->reply($this->tracked, 'ana@segurex.test', ['headers' => $headers]), 'ana@segurex.test');
    }

    public function test_switching_authentication_off_accepts_a_message_without_headers(): void
    {
        $this->configureInbox(['require_authentication' => false]);
        $this->replyUser();

        $outcome = $this->process($this->reply($this->tracked, 'ana@segurex.test', ['headers' => []]));

        $this->assertSame('commented', $outcome->outcome);
    }

    public function test_the_other_gates_still_apply_when_authentication_is_off(): void
    {
        $this->configureInbox(['require_authentication' => false]);

        $this->assertIgnored('unknown_sender', $this->reply($this->tracked, 'ana@segurex.test', ['headers' => []]), 'ana@segurex.test');
    }

    // --- gate f: a known user ----------------------------------------------------------------------------

    public function test_an_unknown_sender_is_ignored_and_nothing_is_created(): void
    {
        $users = User::query()->count();
        $identities = Identity::query()->count();
        $requests = IdentityRequest::query()->count();

        $this->assertIgnored('unknown_sender', $this->reply($this->tracked, 'stranger@example.test'), 'stranger@example.test');

        $this->assertSame($users, User::query()->count());
        $this->assertSame($identities, Identity::query()->count());
        $this->assertSame($requests, IdentityRequest::query()->count());
    }

    public function test_the_address_is_matched_case_insensitively(): void
    {
        $this->replyUser('Ana.Perez@Segurex.TEST');

        $outcome = $this->process($this->reply($this->tracked, 'ana.perez@segurex.test'));

        $this->assertSame('commented', $outcome->outcome);
    }

    public function test_an_identity_whose_company_has_no_tenant_is_not_valid(): void
    {
        $company = Company::factory()->create(['tenant_id' => null]);
        Identity::factory()->create(['user_id' => User::factory()->create(['role' => UserRole::Gerencia])->id, 'company_id' => $company->id, 'tenant_id' => 'T1', 'email' => 'ana@segurex.test']);

        $this->assertIgnored('unknown_sender', $this->reply($this->tracked, 'ana@segurex.test'), 'ana@segurex.test');
    }

    public function test_an_identity_of_a_tenant_that_left_the_allow_list_is_not_valid(): void
    {
        $company = Company::factory()->create(['tenant_id' => 'tenant-now']);
        Identity::factory()->create(['user_id' => User::factory()->create(['role' => UserRole::Gerencia])->id, 'company_id' => $company->id, 'tenant_id' => 'tenant-before', 'email' => 'ana@segurex.test']);

        $this->assertIgnored('unknown_sender', $this->reply($this->tracked, 'ana@segurex.test'), 'ana@segurex.test');
    }

    public function test_two_different_users_with_the_same_address_are_ambiguous(): void
    {
        $this->replyUser('ana@segurex.test');
        $this->replyUser('ana@segurex.test');

        $this->assertIgnored('ambiguous_sender', $this->reply($this->tracked, 'ana@segurex.test'), 'ana@segurex.test');
    }

    public function test_two_identities_of_the_same_user_are_not_ambiguous(): void
    {
        $user = $this->replyUser('ana@segurex.test');
        $company = Company::factory()->create(['tenant_id' => 'tenant-two']);
        Identity::factory()->create(['user_id' => $user->id, 'company_id' => $company->id, 'tenant_id' => 'tenant-two', 'email' => 'ana@segurex.test']);

        $this->assertSame('commented', $this->process($this->reply($this->tracked, 'ana@segurex.test'))->outcome);
    }

    public function test_an_active_notification_recipient_linked_to_a_user_is_known(): void
    {
        $user = $this->replyUser('jhon.login@segurex.test', UserRole::Admin);
        NotificationRecipient::factory()->create(['user_id' => $user->id, 'email' => 'Jhon@Segurex.test', 'kind' => 'daily_digest', 'active' => true]);

        $outcome = $this->process($this->reply($this->tracked, 'jhon@segurex.test'));

        $this->assertSame('commented', $outcome->outcome);
        $this->assertSame($user->id, Comment::query()->value('user_id'));
    }

    public function test_an_inactive_or_unlinked_recipient_is_not_known(): void
    {
        $user = $this->replyUser('off.login@segurex.test', UserRole::Admin);
        NotificationRecipient::factory()->create(['user_id' => $user->id, 'email' => 'off@segurex.test', 'kind' => 'new_app', 'active' => false]);
        NotificationRecipient::factory()->create(['user_id' => null, 'email' => 'nolink@segurex.test', 'kind' => 'new_app', 'active' => true]);

        $this->assertIgnored('unknown_sender', $this->reply($this->tracked, 'off@segurex.test'), 'off@segurex.test');
        InboundMessage::query()->delete();
        $this->assertIgnored('unknown_sender', $this->reply($this->tracked, 'nolink@segurex.test'), 'nolink@segurex.test');
    }

    public function test_two_recipient_rows_for_two_users_are_ambiguous(): void
    {
        foreach (['new_app', 'daily_digest'] as $i => $kind) {
            $user = $this->replyUser("login$i@segurex.test", UserRole::Admin);
            NotificationRecipient::factory()->create(['user_id' => $user->id, 'email' => 'dup@segurex.test', 'kind' => $kind, 'active' => true]);
        }

        $this->assertIgnored('ambiguous_sender', $this->reply($this->tracked, 'dup@segurex.test'), 'dup@segurex.test');
    }

    public function test_the_recipient_list_is_only_a_fallback_for_the_identity(): void
    {
        $viaIdentity = $this->replyUser('ana@segurex.test');
        $other = $this->replyUser('other.login@segurex.test', UserRole::Admin);
        NotificationRecipient::factory()->create(['user_id' => $other->id, 'email' => 'ana@segurex.test', 'kind' => 'new_app', 'active' => true]);

        $this->process($this->reply($this->tracked, 'ana@segurex.test'));

        $this->assertSame($viaIdentity->id, Comment::query()->value('user_id'));
    }

    public function test_a_user_without_a_known_role_may_not_comment(): void
    {
        $user = $this->replyUser();
        DB::table('users')->where('id', $user->id)->update(['role' => 'ghost']);

        $this->assertIgnored('forbidden', $this->reply($this->tracked, 'ana@segurex.test'), 'ana@segurex.test');
    }

    public function test_every_known_role_may_comment_like_on_the_web(): void
    {
        foreach ([UserRole::Admin, UserRole::Gerencia, UserRole::Owner, UserRole::Reader] as $i => $role) {
            $this->replyUser("p$i@segurex.test", $role);

            $this->assertSame('commented', $this->process($this->reply($this->tracked, "p$i@segurex.test"))->outcome, $role->value);
        }
    }

    // --- gate g: rate limit ---------------------------------------------------------------------------------

    public function test_a_user_over_the_hourly_limit_is_ignored(): void
    {
        $this->configureInbox(['max_comments_per_sender_per_hour' => 2]);
        $user = $this->replyUser();
        $this->assertSame('commented', $this->process($this->reply($this->tracked))->outcome);
        $this->assertSame('commented', $this->process($this->reply($this->tracked))->outcome);

        $outcome = $this->process($this->reply($this->tracked));

        $this->assertSame('ignored', $outcome->outcome);
        $this->assertSame('rate_limited', $outcome->reason);
        $this->assertSame(2, Comment::query()->count());
        $this->assertSame('rate_limited', InboundMessage::query()->where('outcome', 'ignored')->sole()->reason);
        $this->assertSame($user->id, Comment::query()->value('user_id'));
    }

    public function test_only_recent_email_comments_of_that_user_count(): void
    {
        $this->configureInbox(['max_comments_per_sender_per_hour' => 2]);
        $user = $this->replyUser();
        $other = $this->replyUser('bob@segurex.test');
        Comment::factory()->create(['app_id' => $this->tracked->id, 'user_id' => $user->id, 'kind' => 'comment']);
        Comment::factory()->create(['app_id' => $this->tracked->id, 'user_id' => $user->id, 'kind' => 'comment']);
        Comment::factory()->create(['app_id' => $this->tracked->id, 'user_id' => $other->id, 'kind' => 'email']);
        Comment::factory()->create(['app_id' => $this->tracked->id, 'user_id' => $other->id, 'kind' => 'email']);
        Comment::factory()->create(['app_id' => $this->tracked->id, 'user_id' => $user->id, 'kind' => 'email', 'created_at' => now()->subMinutes(61)]);

        $this->assertSame('commented', $this->process($this->reply($this->tracked))->outcome);
    }

    // --- gate h: the body --------------------------------------------------------------------------------------

    public function test_a_reply_with_nothing_but_the_quote_is_ignored(): void
    {
        $this->replyUser();
        $body = "El jue, 5 nov 2026 a las 10:00, Tracker <tracker@example.test> escribió:\n> Nueva aplicación registrada";

        $this->assertIgnored('empty_body', $this->reply($this->tracked, 'ana@segurex.test', ['bodyText' => $body]), 'ana@segurex.test');
    }

    public function test_a_reply_with_only_invisible_characters_is_empty(): void
    {
        $this->replyUser();

        $this->assertIgnored('empty_body', $this->reply($this->tracked, 'ana@segurex.test', ['bodyText' => "\u{200B}\u{202E}\x00 \n\n"]), 'ana@segurex.test');
    }

    public function test_attachments_are_ignored_and_not_mentioned(): void
    {
        $this->replyUser();

        $this->process($this->reply($this->tracked, 'ana@segurex.test', ['hasAttachments' => true, 'bodyText' => 'Va el archivo adjunto']));

        $this->assertSame('Va el archivo adjunto', Comment::query()->value('body'));
    }

    // --- dry run ------------------------------------------------------------------------------------------------------

    public function test_a_dry_run_classifies_without_writing_anything(): void
    {
        $this->replyUser();

        $good = $this->process($this->reply($this->tracked), true);
        $bad = $this->process($this->reply($this->tracked, 'stranger@example.test'), true);

        $this->assertSame('commented', $good->outcome);
        $this->assertNull($good->commentId);
        $this->assertSame('unknown_sender', $bad->reason);
        $this->assertSame(0, Comment::query()->count());
        $this->assertSame(0, InboundMessage::query()->count());
        $this->assertSame(0, AuditEntry::query()->where('auditable_type', (new Comment)->getMorphClass())->count());
    }

    // --- one bad message never stops the others ----------------------------------------------------------------------------

    public function test_a_poison_message_is_recorded_as_an_error_and_the_next_one_is_processed(): void
    {
        $this->replyUser();
        $poison = $this->reply($this->tracked, 'ana@segurex.test', ['bodyText' => 'POISON']);
        Comment::creating(function (Comment $comment): void {
            if ($comment->body === 'POISON') {
                throw new RuntimeException('boom with ana@segurex.test and a body');
            }
        });
        $logs = $this->captureLogs();

        $first = $this->process($poison);
        $second = $this->process($this->reply($this->tracked, 'ana@segurex.test', ['bodyText' => 'Texto normal']));

        $this->assertSame('error', $first->outcome);
        $this->assertSame('RuntimeException', $first->reason);
        $this->assertSame('commented', $second->outcome);
        $this->assertSame(['Texto normal'], Comment::query()->pluck('body')->all());
        $row = InboundMessage::query()->where('outcome', 'error')->sole();
        $this->assertSame('RuntimeException', $row->reason);
        $this->assertSame(0, AuditEntry::query()->where('new_values->body', 'POISON')->count());
        $this->assertStringNotContainsString('ana@segurex.test', implode("\n", $logs->getArrayCopy()));
        $this->assertStringNotContainsString('boom', implode("\n", $logs->getArrayCopy()));

        // The poison message is not retried: it is in the ledger.
        $this->assertSame('duplicate', $this->process($poison)->outcome);
    }

    public function test_a_lost_database_connection_aborts_and_records_nothing(): void
    {
        $this->replyUser();
        Comment::creating(function (): void {
            throw $this->connectionLost();
        });

        try {
            $this->process($this->reply($this->tracked));
            $this->fail('A lost connection must abort the run.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('gone away', $e->getMessage());
        }

        $this->assertSame(0, InboundMessage::query()->count(), 'The message is retried on the next run.');
        $this->assertSame(0, Comment::query()->count());
    }

    // --- recipients whose identity was revoked ---------------------------------------------------------------

    public function test_a_linked_recipient_whose_identity_was_revoked_is_unknown(): void
    {
        $company = Company::factory()->create(['tenant_id' => 'tenant-now']);
        $user = User::factory()->create(['role' => UserRole::Admin]);
        Identity::factory()->create(['user_id' => $user->id, 'company_id' => $company->id, 'tenant_id' => 'tenant-removed', 'email' => 'login@segurex.test']);
        NotificationRecipient::factory()->create(['user_id' => $user->id, 'email' => 'jhon@segurex.test', 'kind' => 'new_app', 'active' => true]);

        $this->assertIgnored('unknown_sender', $this->reply($this->tracked, 'jhon@segurex.test'), 'jhon@segurex.test');
    }

    public function test_a_linked_recipient_without_any_identity_is_unknown(): void
    {
        $user = User::factory()->create(['role' => UserRole::Admin]);
        NotificationRecipient::factory()->create(['user_id' => $user->id, 'email' => 'jhon@segurex.test', 'kind' => 'new_app', 'active' => true]);

        $this->assertIgnored('unknown_sender', $this->reply($this->tracked, 'jhon@segurex.test'), 'jhon@segurex.test');
    }

    // --- data at rest --------------------------------------------------------------------------------------------------

    public function test_the_ledger_never_keeps_the_reply_token_of_the_subject(): void
    {
        $this->replyUser();
        $envelope = $this->reply($this->tracked);
        $token = ReplyToken::parse($envelope->subject)[1];

        $this->process($envelope);
        $this->process($this->reply($this->tracked, 'stranger@example.test'));

        $this->assertSame(2, InboundMessage::query()->count());
        foreach (InboundMessage::query()->get() as $row) {
            $this->assertStringNotContainsString($token, (string) $row->subject);
            $this->assertStringContainsString('[#APP-24-…]', (string) $row->subject);
        }
    }

    public function test_plus_addressing_and_aliases_get_a_bad_token_and_nothing_else(): void
    {
        $this->replyUser('ana@segurex.test');
        $subject = 'RE: x '.ReplyToken::tag($this->tracked, 'ana@segurex.test');

        $this->assertIgnored('bad_token', $this->reply($this->tracked, 'ana+tag@segurex.test', ['subject' => $subject]), 'ana+tag@segurex.test');
    }

    // --- transient database failures ---------------------------------------------------------------------------------------

    private function failTimes(int $times, \Closure $error): void
    {
        $left = $times;
        Comment::creating(function () use (&$left, $error): void {
            if ($left-- > 0) {
                throw $error();
            }
        });
    }

    public function test_a_deadlock_is_retried_and_the_reply_still_becomes_a_comment(): void
    {
        $this->replyUser();
        $this->failTimes(2, fn () => $this->deadlock());

        $outcome = $this->process($this->reply($this->tracked));

        $this->assertSame('commented', $outcome->outcome);
        $this->assertSame(1, Comment::query()->count());
        $this->assertSame(1, InboundMessage::query()->where('outcome', 'commented')->count());
    }

    public function test_a_lock_wait_timeout_that_persists_aborts_without_recording_anything(): void
    {
        $this->replyUser();
        $this->failTimes(10, fn () => $this->lockWaitTimeout());

        try {
            $this->process($this->reply($this->tracked));
            $this->fail('A persistent lock failure must abort the run.');
        } catch (Throwable $e) {
            // Laravel turns a lock failure inside a transaction into a DeadlockException.
            $this->assertStringContainsString('Lock wait timeout', $e->getMessage());
        }
        $this->assertSame(0, InboundMessage::query()->count(), 'Nothing is recorded: the message is retried on the next run.');
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_a_lost_connection_is_not_retried_in_the_run(): void
    {
        $this->replyUser();
        $calls = 0;
        Comment::creating(function () use (&$calls): void {
            $calls++;
            throw $this->connectionLost();
        });

        try {
            $this->process($this->reply($this->tracked));
            $this->fail('Expected the connection failure.');
        } catch (QueryException) {
        }

        $this->assertSame(1, $calls);
    }

    // --- hostile text must not be mistaken for a database failure -------------------------------------------------------

    public function test_a_data_error_whose_text_says_deadlock_is_recorded_as_an_error_and_never_aborts_the_run(): void
    {
        $this->replyUser();
        $envelope = $this->reply($this->tracked, 'ana@segurex.test', ['bodyText' => 'Deadlock found when trying to get lock; try restarting transaction']);
        Comment::creating(function (Comment $comment): void {
            throw $this->queryError('22001', 1406, "Data too long for column 'body' at row 1 (value: '{$comment->body}')");
        });

        $outcome = $this->process($envelope);

        // (Laravel itself calls it a DeadlockException because it reads the message; the driver codes say it is not one.)
        $this->assertSame('error', $outcome->outcome);
        $this->assertSame('error', InboundMessage::query()->sole()->outcome);
    }

    public function test_a_unique_violation_quoting_a_lost_connection_message_is_recorded_as_an_error(): void
    {
        $this->replyUser();
        Comment::creating(function (): void {
            throw $this->queryError('23000', 1062, "Duplicate entry 'MySQL server has gone away' for key 'x'");
        });

        $this->assertSame('error', $this->process($this->reply($this->tracked))->outcome);
    }

    public function test_a_real_shaped_deadlock_is_still_retried(): void
    {
        $this->replyUser();
        $this->failTimes(1, fn () => $this->queryError('40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'));

        $this->assertSame('commented', $this->process($this->reply($this->tracked))->outcome);
    }
}
