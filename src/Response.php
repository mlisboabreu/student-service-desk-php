<?php
declare(strict_types=1);

namespace App;

final class Response
{
    /** @param array<string,string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = ['Content-Type' => 'application/json'],
    ) {
    }

    public static function json(int $status, mixed $data): self
    {
        return new self($status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @param list<array{field:string,message:string}> $errors */
    public static function errors(int $status, array $errors): self
    {
        return self::json($status, ['errors' => $errors]);
    }

    public static function error(int $status, string $field, string $message): self
    {
        return self::errors($status, [['field' => $field, 'message' => $message]]);
    }

    public function decoded(): mixed
    {
        return json_decode($this->body, true);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $k => $v) {
            header("$k: $v");
        }
        echo $this->body;
    }
}
