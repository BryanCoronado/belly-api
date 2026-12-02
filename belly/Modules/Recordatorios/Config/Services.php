<?php

namespace Belly\Recordatorios\Config;

use Belly\Recordatorios\UseCases\RecordatorioUseCase;
use CodeIgniter\Config\BaseService;

class Services extends BaseService
{
    public static function RecordatorioUseCase($config = null, bool $getShared = true): RecordatorioUseCase
    {
        if ($getShared) {
            return self::getSharedInstance('RecordatorioUseCase', $config);
        }

        return new RecordatorioUseCase();
    }
}
