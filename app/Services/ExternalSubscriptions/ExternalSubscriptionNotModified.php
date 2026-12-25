<?php

declare(strict_types=1);

namespace App\Services\ExternalSubscriptions;

use RuntimeException;

final class ExternalSubscriptionNotModified extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Источник вернул HTTP 304: подписка не изменена. Новых данных нет, сохранённые конфиги не удалены.');
    }
}
