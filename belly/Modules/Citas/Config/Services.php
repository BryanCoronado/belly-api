<?php

namespace Belly\Citas\Config;

use Belly\Citas\UseCases\CitaUseCase;
use CodeIgniter\Config\BaseService;

class Services extends BaseService
{
    public static function CitaUseCase($config = null, bool $getShared = true): CitaUseCase
    {
        if ($getShared) {
            return self::getSharedInstance('CitaUseCase', $config);
        }

        return new CitaUseCase();
    }
}
