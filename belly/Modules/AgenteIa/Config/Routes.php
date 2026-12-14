<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Asistentes de IA: solo administradores.
$routes->group('v1', ['filter' => ['authFilter', 'rolFilter:admin']], static function ($routes) {
    $routes->group('ia', ['namespace' => 'Belly\AgenteIa\Controllers\Api'], static function ($routes) {
        $routes->get('/', 'AgenteIaControllerApi::estado', ['as' => 'apiv1_ia']);
        $routes->put('conexion', 'AgenteIaControllerApi::conectar', ['as' => 'apiv1_ia_conectar']);
        $routes->delete('conexion', 'AgenteIaControllerApi::desconectar', ['as' => 'apiv1_ia_desconectar']);
        $routes->delete('llaves/(:num)', 'AgenteIaControllerApi::eliminarLlave/$1', ['as' => 'apiv1_ia_llave_eliminar']);

        $routes->post('agentes', 'AgenteIaControllerApi::crear', ['as' => 'apiv1_ia_agentes_crear']);
        $routes->get('agentes/(:num)', 'AgenteIaControllerApi::obtener/$1', ['as' => 'apiv1_ia_agentes_obtener']);
        $routes->put('agentes/(:num)', 'AgenteIaControllerApi::actualizar/$1', ['as' => 'apiv1_ia_agentes_actualizar']);
        $routes->delete('agentes/(:num)', 'AgenteIaControllerApi::eliminar/$1', ['as' => 'apiv1_ia_agentes_eliminar']);
        $routes->post('agentes/(:num)/probar', 'AgenteIaControllerApi::probar/$1', ['as' => 'apiv1_ia_agentes_probar']);

        $routes->post('agentes/(:num)/conocimiento', 'AgenteIaControllerApi::agregarConocimiento/$1', ['as' => 'apiv1_ia_conocimiento_crear']);
        $routes->put('agentes/(:num)/conocimiento/(:num)', 'AgenteIaControllerApi::actualizarConocimiento/$1/$2', ['as' => 'apiv1_ia_conocimiento_actualizar']);
        $routes->delete('agentes/(:num)/conocimiento/(:num)', 'AgenteIaControllerApi::eliminarConocimiento/$1/$2', ['as' => 'apiv1_ia_conocimiento_eliminar']);

        $routes->get('referencias', 'AgenteIaControllerApi::referencias', ['as' => 'apiv1_ia_referencias']);
        $routes->post('referencias', 'AgenteIaControllerApi::guardarReferencia', ['as' => 'apiv1_ia_referencias_guardar']);
        $routes->post('referencias/importar', 'AgenteIaControllerApi::importarReferencias', ['as' => 'apiv1_ia_referencias_importar']);
        $routes->delete('referencias/(:num)', 'AgenteIaControllerApi::eliminarReferencia/$1', ['as' => 'apiv1_ia_referencias_eliminar']);

        $routes->get('pendientes', 'AgenteIaControllerApi::pendientes', ['as' => 'apiv1_ia_pendientes']);
        $routes->post('pendientes/(:num)/registrar', 'AgenteIaControllerApi::registrarPendiente/$1', ['as' => 'apiv1_ia_pendientes_registrar']);
        $routes->post('pendientes/(:num)/descartar', 'AgenteIaControllerApi::descartarPendiente/$1', ['as' => 'apiv1_ia_pendientes_descartar']);
    });
});

// Para los asesores (no solo administradores): qué supo el asistente del cliente y qué pidió.
$routes->group('v1', ['filter' => ['authFilter', 'whatsappFilter']], static function ($routes) {
    $routes->get('ia/conversaciones/(:num)/resumen', 'AgenteIaControllerApi::resumenConversacion/$1', [
        'namespace' => 'Belly\AgenteIa\Controllers\Api',
        'as' => 'apiv1_ia_resumen_conversacion',
    ]);
    $routes->post('ia/conversaciones/(:num)/delegar', 'AgenteIaControllerApi::delegarConversacion/$1', [
        'namespace' => 'Belly\AgenteIa\Controllers\Api',
        'as' => 'apiv1_ia_delegar_conversacion',
    ]);
    $routes->post('ia/conversaciones/(:num)/retirar', 'AgenteIaControllerApi::retirarConversacion/$1', [
        'namespace' => 'Belly\AgenteIa\Controllers\Api',
        'as' => 'apiv1_ia_retirar_conversacion',
    ]);
});
