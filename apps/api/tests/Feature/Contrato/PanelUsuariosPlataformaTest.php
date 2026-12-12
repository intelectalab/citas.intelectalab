<?php

require_once __DIR__ . '/plataforma-helpers.php';

beforeEach(function () {
    $this->as(ctAdminPlataforma());
});

it('las cuentas de la plataforma siguen el contrato al listar, crear, cambiar y dar contraseña', function () {
    $this->assertContrato($this->getJson('/api/admin/platform-users')->assertOk()->json(), 'usuarios-plataforma', 'PlatformUserList');

    $creada = $this->postJson('/api/admin/platform-users', ['first_name' => 'Lia', 'last_name' => 'Soporte', 'email' => 'lia.contrato@plataforma.test', 'role' => 'saas_support'])->assertCreated()->json();
    $this->assertContrato($creada, 'usuarios-plataforma', 'PlatformUserCreated');
    $id = $creada['user']['id'];

    $this->assertContrato($this->putJson("/api/admin/platform-users/{$id}", ['first_name' => 'Lia', 'last_name' => 'Soporte', 'email' => 'lia.contrato@plataforma.test', 'role' => 'saas_admin', 'status' => 'inactive'])->assertOk()->json(), 'usuarios-plataforma', 'PlatformUserSaved');
    $this->assertContrato($this->postJson("/api/admin/platform-users/{$id}/password")->assertOk()->json(), 'usuarios-plataforma', 'PlatformUserPassword');
});

it('el contrato de usuarios de la plataforma está completo y sus rutas existen', function () {
    ctRutasDelContrato('usuarios-plataforma');
});
