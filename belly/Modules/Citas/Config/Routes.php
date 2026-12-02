<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$opciones = ['namespace' => 'Belly\Citas\Controllers\Api'];

// Quien atiende chats puede agendar y ver citas del cliente.
$routes->group('v1/citas', ['filter' => ['authFilter', 'permisosFilter:mod_conversaciones_chat_access,acc_lectura']] + $opciones, static function ($routes) {
    $routes->get('/', 'CitaControllerApi::listar', ['as' => 'apiv1_citas']);
    $routes->get('plantillas', 'CitaControllerApi::plantillas', ['as' => 'apiv1_citas_plantillas']);
    $routes->get('(:num)', 'CitaControllerApi::ver/$1', ['as' => 'apiv1_citas_ver']);
});

$routes->group('v1/citas', ['filter' => ['authFilter', 'permisosFilter:mod_conversaciones_chat_access,acc_crear']] + $opciones, static function ($routes) {
    $routes->post('/', 'CitaControllerApi::crear', ['as' => 'apiv1_citas_crear']);
    $routes->put('(:num)', 'CitaControllerApi::actualizar/$1', ['as' => 'apiv1_citas_actualizar']);
    $routes->put('(:num)/cancelar', 'CitaControllerApi::cancelar/$1', ['as' => 'apiv1_citas_cancelar']);
});
