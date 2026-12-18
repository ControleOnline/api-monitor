<?php

namespace App\Paperclip;

/** Safe failure of a GitHub call: the message never contains the token or the response body. */
final class GithubIssueException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
