<?php

use CodeIgniter\Router\RouteCollection;

// APK público: se puede compartir el enlace sin sesión.
$routes->get('v1/publico/app-asesor.apk', '\Belly\Configuracion\Controllers\Api\EmpresaControllerApi::descargarApkAsesor', ['as' => 'apiv1_publico_app_asesor_apk']);

$routes->group('v1', ['filter' => 'authFilter'], static function ($routes) {
    $routes->group('configuracion', ['namespace' => 'Belly\Configuracion\Controllers\Api'], static function ($routes) {
        $routes->get('mis-apps', 'ConfiguracionControllerApi::listarMisApps', ['as' => 'apiv1_mis_apps']);
    });
    $routes->group('integraciones/whatsapp', ['namespace' => 'Belly\Configuracion\Controllers\Api'], static function ($routes) {
        $routes->get('conectado', 'IntegracionWhatsappControllerApi::conectado', ['as' => 'apiv1_whatsapp_conectado']);
    });
    $routes->group('empresa', ['namespace' => 'Belly\Configuracion\Controllers\Api'], static function ($routes) {
        $routes->get('modo', 'EmpresaControllerApi::leerModo', ['as' => 'apiv1_empresa_modo']);
        $routes->get('cupo', 'EmpresaControllerApi::leerCupo', ['as' => 'apiv1_empresa_cupo']);
        $routes->get('app-asesor', 'EmpresaControllerApi::leerAppAsesor', ['as' => 'apiv1_empresa_app_asesor']);
    });
    $routes->get('tutoriales', '\Belly\Configuracion\Controllers\Api\TutorialControllerApi::publicados', ['as' => 'apiv1_tutoriales']);
});

$routes->group('v1', ['filter' => ['authFilter', 'rolFilter:admin']], static function ($routes) {
    $routes->group('empresa', ['namespace' => 'Belly\Configuracion\Controllers\Api'], static function ($routes) {
        $routes->put('modo', 'EmpresaControllerApi::guardarModo', ['as' => 'apiv1_empresa_modo_guardar']);
        $routes->put('app-asesor', 'EmpresaControllerApi::guardarAppAsesor', ['as' => 'apiv1_empresa_app_asesor_guardar']);
        $routes->get('app-asesor/accesos', 'EmpresaControllerApi::accesosAppAsesor', ['as' => 'apiv1_empresa_app_asesor_accesos']);
        $routes->put('app-asesor/usuarios/(:num)/acceso', 'EmpresaControllerApi::guardarAccesoAppAsesor/$1', ['as' => 'apiv1_empresa_app_asesor_acceso']);
        $routes->post('app-asesor/apk', 'EmpresaControllerApi::subirApkAsesor', ['as' => 'apiv1_empresa_app_asesor_apk']);
        $routes->get('pagos', 'PagoControllerApi::mios', ['as' => 'apiv1_empresa_pagos']);
        $routes->put('suscripcion/renovacion', 'SuscripcionControllerApi::renovacion', ['as' => 'apiv1_empresa_suscripcion_renovacion']);
        $routes->put('adicionales/(:num)', 'AdicionalControllerApi::contratar/$1', ['as' => 'apiv1_empresa_adicional']);
    });
});

$routes->group('v1', ['filter' => ['authFilter', 'rolFilter:admin']], static function ($routes) {
    $routes->group('integraciones/whatsapp', ['namespace' => 'Belly\Configuracion\Controllers\Api'], static function ($routes) {
        $routes->get('/', 'IntegracionWhatsappControllerApi::estado', ['as' => 'apiv1_whatsapp_estado']);
        $routes->get('costos', 'IntegracionWhatsappControllerApi::costos', ['as' => 'apiv1_whatsapp_costos']);
        $routes->delete('/', 'IntegracionWhatsappControllerApi::desconectar', ['as' => 'apiv1_whatsapp_desconectar']);
        $routes->put('app-meta', 'IntegracionWhatsappControllerApi::guardarAppMeta', ['as' => 'apiv1_whatsapp_app_meta']);
        $routes->post('regenerar-token', 'IntegracionWhatsappControllerApi::regenerarToken', ['as' => 'apiv1_whatsapp_regenerar_token']);
        $routes->post('numeros', 'IntegracionWhatsappControllerApi::conectarNumero', ['as' => 'apiv1_whatsapp_conectar_numero']);
        $routes->delete('numeros/(:num)', 'IntegracionWhatsappControllerApi::desconectarNumero/$1', ['as' => 'apiv1_whatsapp_desconectar_numero']);
    });
});

$routes->group('v1', ['filter' => ['authFilter', 'rolFilter:admin']], static function ($routes) {
    $routes->group('configuracion', ['namespace' => 'Belly\Configuracion\Controllers\Api'], static function ($routes) {
        $routes->get('apps-disponibles', 'ConfiguracionControllerApi::listarAppsDisponibles', ['as' => 'apiv1_apps_disponibles']);
        $routes->get('apps', 'ConfiguracionControllerApi::listarApps', ['as' => 'apiv1_apps']);
        $routes->get('apps/(:num)/usuarios', 'ConfiguracionControllerApi::listarUsuariosPorApp/$1', ['as' => 'apiv1_app_usuarios']);
        $routes->post('apps/(:num)/usuarios', 'ConfiguracionControllerApi::asignarUsuarioAApp/$1', ['as' => 'apiv1_app_asignar_usuario']);
        $routes->delete('apps/(:num)/usuarios/(:num)', 'ConfiguracionControllerApi::desasignarUsuarioDeApp/$1/$2', ['as' => 'apiv1_app_desasignar_usuario']);
        $routes->get('portafolios-con-apps', 'ConfiguracionControllerApi::listarPortafoliosConApps', ['as' => 'apiv1_portafolios_con_apps']);
        $routes->post('crear-app', 'ConfiguracionControllerApi::crearApp', ['as' => 'apiv1_crear_app']);
    });
});

$routes->group('v1', ['filter' => ['authFilter', 'rolFilter:operador']], static function ($routes) {
    $routes->group('configuracion', ['namespace' => 'Belly\Configuracion\Controllers\Api'], static function ($routes) {
        $routes->get('empresas', 'EmpresaControllerApi::listar', ['as' => 'apiv1_empresas']);
        $routes->get('presencia', 'EmpresaControllerApi::presencia', ['as' => 'apiv1_presencia']);
        $routes->put('empresas/(:num)/estado', 'EmpresaControllerApi::cambiarEstado/$1', ['as' => 'apiv1_empresas_estado']);
        $routes->put('empresas/(:num)/clave', 'EmpresaControllerApi::cambiarClave/$1', ['as' => 'apiv1_empresas_clave']);
        $routes->post('empresas/(:num)/entrar', 'EmpresaControllerApi::entrarComo/$1', ['as' => 'apiv1_empresas_entrar']);
        $routes->put('empresas/(:num)/plan', 'PlanControllerApi::asignar/$1', ['as' => 'apiv1_empresas_plan']);
        $routes->get('empresas/(:num)/suscripcion', 'SuscripcionControllerApi::detalle/$1', ['as' => 'apiv1_empresas_suscripcion']);
        $routes->post('empresas/(:num)/suscripcion/(:segment)', 'SuscripcionControllerApi::accion/$1/$2', ['as' => 'apiv1_empresas_suscripcion_accion']);
        $routes->post('empresas', 'EmpresaControllerApi::crear', ['as' => 'apiv1_empresas_crear']);
        $routes->get('planes/vista', 'PlanControllerApi::vistaMonedas', ['as' => 'apiv1_planes_vista']);
        $routes->get('planes', 'PlanControllerApi::listar', ['as' => 'apiv1_planes']);
        $routes->post('planes', 'PlanControllerApi::crear', ['as' => 'apiv1_planes_crear']);
        $routes->put('planes/(:num)', 'PlanControllerApi::actualizar/$1', ['as' => 'apiv1_planes_actualizar']);
        $routes->delete('planes/(:num)', 'PlanControllerApi::eliminar/$1', ['as' => 'apiv1_planes_eliminar']);
        $routes->get('adicionales', 'AdicionalControllerApi::listar', ['as' => 'apiv1_adicionales']);
        $routes->post('adicionales', 'AdicionalControllerApi::crear', ['as' => 'apiv1_adicionales_crear']);
        $routes->put('adicionales/(:num)', 'AdicionalControllerApi::actualizar/$1', ['as' => 'apiv1_adicionales_actualizar']);
        $routes->delete('adicionales/(:num)', 'AdicionalControllerApi::eliminar/$1', ['as' => 'apiv1_adicionales_eliminar']);
        $routes->get('pagos', 'PagoControllerApi::listar', ['as' => 'apiv1_pagos']);
        $routes->post('pagos', 'PagoControllerApi::crear', ['as' => 'apiv1_pagos_crear']);
        $routes->put('pagos/(:num)', 'PagoControllerApi::marcar/$1', ['as' => 'apiv1_pagos_marcar']);
        $routes->get('tutoriales', 'TutorialControllerApi::listar', ['as' => 'apiv1_tutoriales_todos']);
        $routes->post('tutoriales', 'TutorialControllerApi::crear', ['as' => 'apiv1_tutoriales_crear']);
        $routes->put('tutoriales/orden', 'TutorialControllerApi::ordenar', ['as' => 'apiv1_tutoriales_orden']);
        $routes->put('tutoriales/(:num)', 'TutorialControllerApi::actualizar/$1', ['as' => 'apiv1_tutoriales_actualizar']);
        $routes->delete('tutoriales/(:num)', 'TutorialControllerApi::eliminar/$1', ['as' => 'apiv1_tutoriales_eliminar']);
    });
});

// Lo llama el servidor de tiempo real: termina pruebas, abre cobros de renovación y suspende a quien no pagó.
$routes->post('v1/interno/suscripciones/procesar', '\Belly\Configuracion\Controllers\Api\SuscripcionControllerApi::procesar', ['as' => 'apiv1_suscripciones_procesar']);
