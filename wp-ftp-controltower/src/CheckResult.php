<?php

class CheckResult
{
    private string $key;
    private string $status;
    private mixed $value;
    private string $message;
    private bool $partial;

    public function __construct(string $key, string $status, mixed $value, string $message, bool $partial = false)
    {
        $this->key = $key;
        $this->status = $status;
        $this->value = $value;
        $this->message = $message;
        $this->partial = $partial;
    }

    public function key(): string
    {
        return $this->key;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function value(): mixed
    {
        return $this->value;
    }

    public function message(): string
    {
        return $this->message;
    }

    public function isPartial(): bool
    {
        return $this->partial;
    }

    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'status' => $this->status,
            'value' => $this->value,
            'message' => $this->message,
            'partial' => $this->partial,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self($data['key'], $data['status'], $data['value'], $data['message'], $data['partial']);
    }
}
