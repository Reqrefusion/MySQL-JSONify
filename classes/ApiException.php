<?php

/** An error that is safe to show to the API client. */
class ApiException extends Exception
{
    public int $status;
    public array $headers;

    public function __construct(string $message, int $status = 400, array $headers = array())
    {
        parent::__construct($message);
        $this->status = $status;
        $this->headers = $headers;
    }
}
