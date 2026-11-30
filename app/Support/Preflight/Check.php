<?php

namespace App\Support\Preflight;

/**
 * The result of one preflight check. `detail` is for a person reading the screen: it names settings and counts,
 * never a value that is a secret.
 */
final class Check
{
    public const PASS = 'pass';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    private function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly string $label,
        public readonly string $detail,
    ) {}

    public static function pass(string $id, string $label, string $detail = ''): self
    {
        return new self($id, self::PASS, $label, $detail);
    }

    public static function warn(string $id, string $label, string $detail): self
    {
        return new self($id, self::WARN, $label, $detail);
    }

    public static function fail(string $id, string $label, string $detail): self
    {
        return new self($id, self::FAIL, $label, $detail);
    }

    /** @return array{id: string, status: string, label: string, detail: string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'status' => $this->status, 'label' => $this->label, 'detail' => $this->detail];
    }
}
