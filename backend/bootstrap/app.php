<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Lotto\Kernel\Identidad\Domain\Excepcion\EntidadYaTieneOperadorActivo;
use Lotto\Kernel\Identidad\Domain\Excepcion\RolInmutable;
use Lotto\KernelLaravel\Dispositivo\VerifyMac;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // API pura: nunca redirigir invitados a una ruta web (route('login') no existe);
        // siempre lanzar AuthenticationException → 401 JSON, con o sin cabecera Accept
        $middleware->redirectGuestsTo(fn () => throw new AuthenticationException('No autenticado.'));

        // Middlewares globales (si necesitas)
        $middleware->api(prepend: [
            EnsureFrontendRequestsAreStateful::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'api/*',
        ]);

        // Registrar middlewares alias para usar en rutas
        $middleware->alias([
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'verify.mac' => VerifyMac::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // API pura: siempre renderizar JSON (healthchecks y clientes sin cabecera Accept incluidos)
        $exceptions->shouldRenderJsonWhen(fn () => true);

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Recurso no encontrado.'], 404);
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'No autenticado.'], 401);
            }
        });

        $exceptions->render(function (AuthorizationException|UnauthorizedException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'No autorizado.'], 403);
            }
        });

        $exceptions->render(function (ModelNotFoundException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Recurso no encontrado.'], 404);
            }
        });

        // URL firmada inválida o expirada (REQ-A2): siempre JSON 403.
        $exceptions->render(function (InvalidSignatureException $e, Request $request) {
            return response()->json(['message' => 'Firma de URL inválida o expirada.'], 403);
        });

        // El rol de un usuario no cambia una vez asignado: es un error de
        // dominio, no de autorización, y se responde con la forma de error de
        // regla de negocio que ya usa la API (422 con `errors.role`). Es un
        // resultado esperado, no una falla: no se registra como error.
        $exceptions->dontReport(RolInmutable::class);

        $exceptions->render(function (RolInmutable $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['role' => [$e->getMessage()]],
            ], 422);
        });

        // Una entidad tiene como máximo un operador activo: activar un segundo
        // operador es un error de dominio, no un reemplazo, y se responde con
        // la misma forma de error de regla de negocio (422 con
        // `errors.operador`). Es un resultado esperado, no una falla: no se
        // registra como error.
        $exceptions->dontReport(EntidadYaTieneOperadorActivo::class);

        $exceptions->render(function (EntidadYaTieneOperadorActivo $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['operador' => [$e->getMessage()]],
            ], 422);
        });
    })->create();
