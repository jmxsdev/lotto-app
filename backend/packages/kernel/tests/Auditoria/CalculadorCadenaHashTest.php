<?php

namespace Lotto\Kernel\Tests\Auditoria;

use DateTimeImmutable;
use DateTimeZone;
use Lotto\Kernel\Auditoria\Domain\CalculadorCadenaHash;
use Lotto\Kernel\Auditoria\Domain\Excepcion\FilaNoCodificable;
use PHPUnit\Framework\TestCase;

final class CalculadorCadenaHashTest extends TestCase
{
    private CalculadorCadenaHash $hasher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hasher = new CalculadorCadenaHash;
    }

    public function test_json_canonico_ordena_las_claves_recursivamente(): void
    {
        $filaA = ['b' => 2, 'a' => ['d' => 4, 'c' => 3]];
        $filaB = ['a' => ['c' => 3, 'd' => 4], 'b' => 2];

        $this->assertSame('{"a":{"c":3,"d":4},"b":2}', $this->hasher->jsonCanonico($filaA));
        $this->assertSame($this->hasher->jsonCanonico($filaA), $this->hasher->jsonCanonico($filaB));
    }

    public function test_json_canonico_conserva_orden_de_listas_unicode_y_slashes(): void
    {
        $this->assertSame(
            '{"list":[3,1,2],"nested":[{"x":1,"y":2}]}',
            $this->hasher->jsonCanonico(['list' => [3, 1, 2], 'nested' => [['y' => 2, 'x' => 1]]]),
        );

        $json = $this->hasher->jsonCanonico([
            'url' => 'https://example.com/a/b',
            'text' => 'ñandú',
        ]);

        $this->assertSame('{"text":"ñandú","url":"https://example.com/a/b"}', $json);
        $this->assertStringNotContainsString('\\/', $json);
        $this->assertStringNotContainsString('\\u00f1', $json);
    }

    public function test_json_canonico_normaliza_fechas_a_iso_utc(): void
    {
        $this->assertSame(
            '{"occurred_at":"2026-11-05T14:30:00Z"}',
            $this->hasher->jsonCanonico([
                'occurred_at' => new DateTimeImmutable('2026-11-05 10:30:00', new DateTimeZone('America/Caracas')),
            ]),
        );
    }

    public function test_json_canonico_falla_duro_si_la_fila_no_se_puede_codificar(): void
    {
        $this->expectException(FilaNoCodificable::class);
        $this->expectExceptionMessage('Unable to encode the audit row as canonical JSON.');

        $this->hasher->jsonCanonico(['texto' => "\xB1\x31"]);
    }

    public function test_el_hash_es_sha256_del_hash_previo_mas_salto_de_linea_mas_json_canonico(): void
    {
        $previo = str_repeat('a', 64);
        $fila = ['b' => 2, 'a' => 1];

        $this->assertSame(
            hash('sha256', $previo."\n".$this->hasher->jsonCanonico($fila)),
            $this->hasher->hash($previo, $fila),
        );

        $this->assertSame(
            hash('sha256', "\n".$this->hasher->jsonCanonico($fila)),
            $this->hasher->hash(null, $fila),
        );
    }

    public function test_verificar_acepta_el_hash_correcto_y_rechaza_manipulaciones(): void
    {
        $previo = str_repeat('a', 64);
        $fila = ['id' => 1, 'action' => 'user.deleted'];
        $hash = $this->hasher->hash($previo, $fila);

        $this->assertTrue($this->hasher->verificar($previo, $fila, $hash));
        $this->assertFalse($this->hasher->verificar($previo, ['id' => 2] + $fila, $hash));
        $this->assertFalse($this->hasher->verificar(str_repeat('b', 64), $fila, $hash));
        $this->assertFalse($this->hasher->verificar($previo, $fila, str_repeat('0', 64)));
    }

    /**
     * Vector dorado: fija los bytes exactos del algoritmo. Si el hash o el JSON
     * canónico cambian, este test rompe a propósito.
     */
    public function test_vector_dorado_de_la_cadena(): void
    {
        $fila = [
            'event_uuid' => '00000000-0000-4000-8000-000000000001',
            'schema_version' => 1,
            'occurred_at' => '2026-11-05 15:04:05',
            'actor_type' => 'user',
            'actor_id' => 7,
            'actor_label' => 'j***@example.com',
            'actor_roles' => ['master'],
            'action' => 'banca.updated',
            'entity_type' => 'banca',
            'entity_id' => 9,
            'banca_id' => 3,
            'grupo_id' => null,
            'agencia_id' => null,
            'taquilla_id' => null,
            'before' => ['name' => 'Anterior'],
            'after' => ['name' => 'Nueva'],
            'context' => null,
            'reason_code' => 'data_correction',
            'reason_text' => 'Corrección',
            'ip' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'request_id' => 'req-1',
            'job_id' => null,
        ];

        $this->assertSame(
            '{"action":"banca.updated","actor_id":7,"actor_label":"j***@example.com","actor_roles":["master"],'
            .'"actor_type":"user","after":{"name":"Nueva"},"agencia_id":null,"banca_id":3,'
            .'"before":{"name":"Anterior"},"context":null,"entity_id":9,"entity_type":"banca",'
            .'"event_uuid":"00000000-0000-4000-8000-000000000001","grupo_id":null,"ip":"127.0.0.1",'
            .'"job_id":null,"occurred_at":"2026-11-05 15:04:05","reason_code":"data_correction",'
            .'"reason_text":"Corrección","request_id":"req-1","schema_version":1,"taquilla_id":null,'
            .'"user_agent":"phpunit"}',
            $this->hasher->jsonCanonico($fila),
        );

        $this->assertSame(
            'acd9767788a0c4a8c1a7b34d898f773016481b5f6ec5a53f3fd8d8eba6d611e3',
            $this->hasher->hash(str_repeat('a', 64), $fila),
        );

        $this->assertSame(
            '6501209ca466997c2a2b61cc205f50db800f607dfe976fa6c4cde98c9186224e',
            $this->hasher->hash(null, $fila),
        );
    }
}
