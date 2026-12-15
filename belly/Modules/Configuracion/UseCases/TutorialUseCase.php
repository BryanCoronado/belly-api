<?php

namespace Belly\Configuracion\UseCases;

use Belly\Services\Autorizacion;

/** Tutoriales en video que el dueño de la plataforma publica para todas las empresas. */
class TutorialUseCase
{
    private const TABLA = 'tutorial';

    /** @return list<array<string, mixed>> */
    public function publicados(): array
    {
        return $this->filas(true);
    }

    /** @return list<array<string, mixed>> */
    public function todos(): array
    {
        $this->exigirDueno();

        return $this->filas(false);
    }

    /**
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function guardar(array $datos, ?int $id = null): array
    {
        $this->exigirDueno();
        $db = db_connect();

        $titulo = trim((string) ($datos['titulo'] ?? ''));
        if (mb_strlen($titulo) < 3) {
            throw new \InvalidArgumentException('Ponle un título de al menos 3 letras.');
        }
        $youtubeId = self::idDeYoutube((string) ($datos['enlace'] ?? $datos['youtube_id'] ?? ''));
        if ($youtubeId === null) {
            throw new \InvalidArgumentException('Pega un enlace de YouTube válido, por ejemplo https://youtu.be/XXXXXXXXXXX.');
        }

        $fila = [
            'titulo' => mb_substr($titulo, 0, 150),
            'descripcion' => mb_substr(trim((string) ($datos['descripcion'] ?? '')), 0, 500),
            'youtube_id' => $youtubeId,
            'activo' => ($datos['activo'] ?? true) ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($id !== null) {
            if ($db->table(self::TABLA)->where('id', $id)->countAllResults() === 0) {
                throw new \InvalidArgumentException('Ese tutorial no existe.');
            }
            $db->table(self::TABLA)->where('id', $id)->update($fila);
        } else {
            $ultimo = (int) ($db->table(self::TABLA)->selectMax('orden')->get()->getRow('orden') ?? 0);
            $fila['orden'] = $ultimo + 1;
            $fila['created_at'] = $fila['updated_at'];
            $db->table(self::TABLA)->insert($fila);
            $id = (int) $db->insertID();
        }

        return $this->formatear((array) $db->table(self::TABLA)->where('id', $id)->get()->getRowArray());
    }

    public function eliminar(int $id): void
    {
        $this->exigirDueno();
        db_connect()->table(self::TABLA)->where('id', $id)->delete();
        $this->renumerar();
    }

    /**
     * @param list<int|string> $ids Todos los tutoriales en el orden nuevo.
     * @return list<array<string, mixed>>
     */
    public function ordenar(array $ids): array
    {
        $this->exigirDueno();
        $db = db_connect();
        $existentes = array_map('intval', array_column($db->table(self::TABLA)->select('id')->get()->getResultArray(), 'id'));

        $orden = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if (in_array($id, $existentes, true) && ! in_array($id, $orden, true)) {
                $orden[] = $id;
            }
        }
        foreach ($existentes as $id) {
            if (! in_array($id, $orden, true)) {
                $orden[] = $id;
            }
        }

        $db->transStart();
        foreach ($orden as $posicion => $id) {
            $db->table(self::TABLA)->where('id', $id)->update(['orden' => $posicion + 1]);
        }
        $db->transComplete();

        return $this->filas(false);
    }

    /** Acepta el enlace de YouTube en cualquier forma (watch, youtu.be, shorts, embed, live) o el id suelto. */
    public static function idDeYoutube(string $enlace): ?string
    {
        $enlace = trim($enlace);
        if (preg_match('/^[A-Za-z0-9_-]{11}$/', $enlace) === 1) {
            return $enlace;
        }
        $patron = '~^(?:https?://)?(?:www\.|m\.|music\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|embed/|live/|v/)|youtube-nocookie\.com/embed/|youtu\.be/)([A-Za-z0-9_-]{11})(?:[?&#/].*)?$~i';

        return preg_match($patron, $enlace, $m) === 1 ? $m[1] : null;
    }

    /** @return list<array<string, mixed>> */
    private function filas(bool $soloActivos): array
    {
        $db = db_connect();
        if (! $db->tableExists(self::TABLA)) {
            return [];
        }
        $consulta = $db->table(self::TABLA)->orderBy('orden', 'ASC')->orderBy('id', 'ASC');
        if ($soloActivos) {
            $consulta->where('activo', 1);
        }

        return array_map(fn (array $fila): array => $this->formatear($fila), $consulta->get()->getResultArray());
    }

    /**
     * @param array<string, mixed> $fila
     * @return array<string, mixed>
     */
    private function formatear(array $fila): array
    {
        return [
            'id' => (int) $fila['id'],
            'titulo' => (string) $fila['titulo'],
            'descripcion' => (string) ($fila['descripcion'] ?? ''),
            'youtube_id' => (string) $fila['youtube_id'],
            'orden' => (int) $fila['orden'],
            'activo' => (int) $fila['activo'] === 1,
        ];
    }

    private function renumerar(): void
    {
        $this->ordenar(array_column($this->filas(false), 'id'));
    }

    private function exigirDueno(): void
    {
        Autorizacion::exigirOperadorPlataforma('Solo el dueño puede administrar los tutoriales.');
    }
}
