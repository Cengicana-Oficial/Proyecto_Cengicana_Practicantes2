<?php
declare(strict_types=1);

final class VisitStorage
{
    private const ALLOWED_MIME_TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    public static function storeUploadedFile(array $file, string $category, array $allowedExtensions): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            throw new RuntimeException('El archivo no se recibió correctamente.');
        }
        if ((int) ($file['size'] ?? 0) > 10 * 1024 * 1024) {
            throw new RuntimeException('El archivo excede el máximo permitido de 10 MB.');
        }

        $original = (string) ($file['name'] ?? 'documento');
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!in_array($extension, $allowedExtensions, true)) {
            throw new RuntimeException('El tipo de archivo no está permitido.');
        }
        $mime = mime_content_type((string) $file['tmp_name']) ?: 'application/octet-stream';
        // En Windows, DOCX/XLSX suelen detectarse como application/zip. Se
        // valida también la extensión permitida para conservar esos formatos
        // al guardarlos en el bucket privado.
        if ($mime === 'application/zip') {
            $mime = [
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ][$extension] ?? $mime;
        }
        if (!isset(self::ALLOWED_MIME_TYPES[$mime])) {
            throw new RuntimeException('El contenido del archivo no coincide con un PDF o imagen válida.');
        }
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }

        $baseName = pathinfo($original, PATHINFO_FILENAME);
        $safeName = trim((string) preg_replace('/[^a-zA-Z0-9_-]+/', '_', $baseName), '_');
        $safeName = $safeName !== '' ? $safeName : 'documento';
        $filename = gmdate('YmdHis') . '_' . bin2hex(random_bytes(5)) . '_' . $safeName . '.' . $extension;

        // Los documentos se guardan en visitas/uploads/<categoria> (en produccion, bind mount
        // de uploads/visitas; ver docker-compose.prod.yml). Apache no ejecuta nada ahi.
        $folder = self::baseDir() . '/' . $category;
        if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new RuntimeException('No se pudo crear la carpeta de documentos.');
        }
        $destination = $folder . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file((string) $file['tmp_name'], $destination)) {
            throw new RuntimeException('No se pudo guardar el archivo.');
        }
        return [$destination, $filename];
    }

    private static function baseDir(): string
    {
        return dirname(__DIR__) . '/uploads';
    }

    /** Ruta absoluta de un documento guardado, solo si esta dentro de visitas/uploads. */
    private static function resolve(string $path): ?string
    {
        $base = realpath(self::baseDir());
        $absoluta = str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
        $candidate = $absoluta ? $path : self::baseDir() . '/' . $path;
        $real = realpath($candidate);
        if ($base === false || $real === false || !is_file($real) || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $real;
    }

    public static function streamObject(string $objectPath, string $downloadName): void
    {
        $path = self::resolve($objectPath);
        if ($path === null) {
            http_response_code(404);
            exit('Documento no encontrado.');
        }
        header('Content-Type: ' . (mime_content_type($path) ?: 'application/octet-stream'));
        header('Content-Disposition: inline; filename="' . str_replace('"', '', basename($downloadName)) . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    public static function deleteObject(string $objectPath): void
    {
        $path = self::resolve($objectPath);
        if ($path !== null) {
            @unlink($path);
        }
    }
}
