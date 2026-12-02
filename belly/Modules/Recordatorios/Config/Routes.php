<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$opciones = ['namespace' => 'Belly\Recordatorios\Controllers\Api'];

// Mismo permiso que envíos: quien ya puede hacer campañas puede programar recordatorios.
$routes->group('v1/recordatorios', ['filter' => ['authFilter', 'permisosFilter:mod_envios_masivos_access,acc_lectura']] + $opciones, static function ($routes) {
    $routes->get('/', 'RecordatorioControllerApi::listar', ['as' => 'apiv1_recordatorios']);
    $routes->get('plantillas', 'RecordatorioControllerApi::plantillas', ['as' => 'apiv1_recordatorios_plantillas']);
    $routes->post('audiencia', 'RecordatorioControllerApi::audiencia', ['as' => 'apiv1_recordatorios_audiencia']);
    $routes->get('(:num)', 'RecordatorioControllerApi::ver/$1', ['as' => 'apiv1_recordatorios_ver']);
});

$routes->group('v1/recordatorios', ['filter' => ['authFilter', 'permisosFilter:mod_envios_masivos_access,acc_crear']] + $opciones, static function ($routes) {
    $routes->post('/', 'RecordatorioControllerApi::crear', ['as' => 'apiv1_recordatorios_crear']);
    $routes->put('(:num)/cancelar', 'RecordatorioControllerApi::cancelar/$1', ['as' => 'apiv1_recordatorios_cancelar']);
    $routes->put('(:num)/reintentar', 'RecordatorioControllerApi::reintentar/$1', ['as' => 'apiv1_recordatorios_reintentar']);
});

$routes->post('v1/interno/recordatorios/procesar', 'RecordatorioInternoControllerApi::procesar', $opciones + ['as' => 'apiv1_recordatorios_procesar']);
