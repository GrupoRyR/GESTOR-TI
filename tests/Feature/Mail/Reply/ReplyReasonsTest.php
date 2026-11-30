<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Reply\ReplyReasons;
use App\Mail\Reply\SenderResolver;
use Illuminate\Support\Facades\File;
use ReflectionClass;
use Tests\TestCase;

/**
 * Every reason code the poller can write to the ledger has a neutral Spanish label. The codes are class constants, and
 * the code that raises them must use the constants, so adding a code without a label fails here.
 */
class ReplyReasonsTest extends TestCase
{
    /** @return list<string> the values of the reason constants, derived by reflection */
    private function codes(): array
    {
        $constants = (new ReflectionClass(ReplyReasons::class))->getConstants();
        unset($constants['LABELS'], $constants['GRAPH_STATUS_LABEL']);

        return array_values($constants);
    }

    public function test_the_known_codes_are_the_ones_the_poller_can_raise(): void
    {
        $this->assertEqualsCanonicalizing([
            'no_sender', 'self', 'auto_reply', 'no_token', 'app_not_found', 'sender_mismatch', 'bad_token', 'auth_failed', 'auth_temperror',
            'unknown_sender', 'ambiguous_sender', 'forbidden', 'rate_limited', 'empty_body', 'gone',
            'graph_unfetchable', 'graph_malformed', 'too_large',
        ], $this->codes());
    }

    public function test_every_code_has_a_label_and_every_label_has_a_code(): void
    {
        $labels = ReplyReasons::LABELS;

        $this->assertEqualsCanonicalizing($this->codes(), array_keys($labels), 'Codes and labels must match one to one.');

        foreach ($labels as $code => $label) {
            $this->assertNotSame('', trim($label), "The label of {$code} is empty.");
            $this->assertNotSame($code, $label, "The label of {$code} is just the code.");
            $this->assertSame($label, ReplyReasons::label($code));
        }
    }

    public function test_the_sender_resolver_codes_are_the_same_constants(): void
    {
        $this->assertSame(SenderResolver::UNKNOWN, ReplyReasons::UNKNOWN_SENDER);
        $this->assertSame(SenderResolver::AMBIGUOUS, ReplyReasons::AMBIGUOUS_SENDER);
    }

    public function test_a_graph_status_code_is_described_with_its_number(): void
    {
        $this->assertStringContainsString('429', (string) ReplyReasons::label('graph_429'));
        $this->assertStringContainsString('410', (string) ReplyReasons::label('graph_410'));
        $this->assertNull(ReplyReasons::label('graph_'), 'No status, no label.');
        $this->assertNull(ReplyReasons::label('graph_12345'));
        $this->assertNull(ReplyReasons::label('graph_4x4'));
    }

    public function test_unknown_codes_have_no_label_so_the_page_falls_back_to_the_raw_code(): void
    {
        foreach (['RuntimeException', 'database', '', null, 'NO_TOKEN', ' no_token'] as $code) {
            $this->assertNull(ReplyReasons::label($code), var_export($code, true));
        }
    }

    public function test_the_code_that_raises_a_reason_uses_the_constants_not_string_literals(): void
    {
        // A new literal would be a code with no constant and so no label. Dynamic reasons (a class name, graph_<status>)
        // are built in code and are not literals.
        $offenders = [];

        foreach (File::allFiles(app_path()) as $file) {
            $source = $file->getContents();

            if (preg_match_all('/ReplyOutcome::(?:ignored|error)\(\s*[\'"][^\'"]*[\'"]/', $source, $matches)) {
                $offenders[] = $file->getRelativePathname().': '.implode(', ', $matches[0]);
            }
        }

        $prefilter = (string) file_get_contents(app_path('Mail/Reply/ReplyPrefilter.php'));
        if (preg_match_all('/return\s+[\'"][a-z_]+[\'"]/', $prefilter, $matches)) {
            $offenders[] = 'Mail/Reply/ReplyPrefilter.php: '.implode(', ', $matches[0]);
        }

        $this->assertSame([], $offenders, "Use the ReplyReasons constants:\n".implode("\n", $offenders));
    }
}
