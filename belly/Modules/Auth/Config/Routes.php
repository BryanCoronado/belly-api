<?php

use CodeIgniter\Router\RouteCollection;

$routes->group('v1', ['filter' => 'authFilter'], static function ($routes) {

    $routes->group('auth', ['namespace' => 'Belly\Auth\Controllers\Api'], static function ($routes) {
        $routes->post('login', 'AuthController::login', ['as' => 'apiv1_auth_login', 'filter' => NULL]);
        $routes->post('registro', 'AuthController::registro', ['as' => 'apiv1_auth_registro', 'filter' => NULL]);
        $routes->get('planes', 'AuthController::planesRegistro', ['as' => 'apiv1_auth_planes', 'filter' => NULL]);
        $routes->post('consultar-documento', 'AuthController::consultarDocumento', ['as' => 'apiv1_auth_consultar_documento', 'filter' => NULL]);
        $routes->get('permisos', 'AuthController::getProcedure', ['as' => 'apiv1_auth_procedure']);
        $routes->get('roles', 'AuthController::getRoles', ['as' => 'apiv1_auth_roles']);
        $routes->get('logout', 'AuthController::logout', ['as' => 'apiv1_auth_logout']);
        $routes->post('token-descarga', 'AuthController::tokenDescarga', ['as' => 'apiv1_auth_token_descarga']);
        $routes->get('tiempo-real', 'AuthController::tiempoReal', ['as' => 'apiv1_auth_tiempo_real']);
        $routes->post('presencia', 'AuthController::presencia', ['as' => 'apiv1_auth_presencia']);
        $routes->post('impersonar/(:num)', 'AuthController::impersonar/$1', ['as' => 'apiv1_auth_impersonar']);
        $routes->post('dispositivos', 'AuthController::registrarDispositivo', ['as' => 'apiv1_auth_dispositivos_registrar']);
        $routes->put('dispositivos/activo', 'AuthController::marcarDispositivoActivo', ['as' => 'apiv1_auth_dispositivos_activo']);
        $routes->post('dispositivos/desactivar', 'AuthController::desactivarDispositivo', ['as' => 'apiv1_auth_dispositivos_borrar']);
    });
});
