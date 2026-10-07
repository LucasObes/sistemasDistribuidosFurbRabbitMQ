<?php

declare(strict_types=1);

namespace app\services;

interface PublisherService
{
    public function publish(array $message): void;
}
