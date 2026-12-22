<?php
declare(strict_types=1);

namespace App\Service\Analytics;

use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\HttpException;
use RuntimeException;

final class FileDownloads
{
    public const MAX_BYTES = 52428800; // 50 MiB, the standard CAPS upload limit

    public function __construct(private readonly Connection $connection)
    {
    }

    /** One bounded, consistent SELECT, no raw content in GraphQL. */
    public function fetch(string $kind, int $id): array
    {
        $table = match ($kind) {
            'documents' => 'documents',
            'proposal-attachments' => 'attachments',
            'form-attachments' => 'form_attachments',
            'thesis-attachments' => 'thesis_defense_attachments',
            default => throw new NotFoundException(),
        };
        $length = $this->connection->getDriver() instanceof Sqlite ? 'LENGTH(data)' : 'OCTET_LENGTH(data)';
        $row = $this->connection->execute(
            "SELECT filename, mimetype, $length AS size, CASE WHEN $length <= " . self::MAX_BYTES
            . " THEN data ELSE NULL END AS contents FROM $table WHERE id = :id",
            ['id' => $id], ['id' => 'integer']
        )->fetch('assoc');
        if (!$row || $row['size'] === null) {
            throw new NotFoundException();
        }
        $size = (int)$row['size'];
        if ($size > self::MAX_BYTES) {
            throw new HttpException('File exceeds the download limit.', 413);
        }
        $stream = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to allocate download stream.');
        }
        if (is_resource($row['contents'])) {
            $written = stream_copy_to_stream($row['contents'], $stream, self::MAX_BYTES + 1);
            fclose($row['contents']);
        } else {
            $written = is_string($row['contents']) ? fwrite($stream, $row['contents']) : false;
        }
        unset($row['contents']);
        if ($written !== $size) {
            fclose($stream);
            throw new RuntimeException('File size mismatch.');
        }
        rewind($stream);
        $filename = preg_replace('/[^a-zA-Z0-9._ -]/u', '_', basename(str_replace('\\', '/', (string)$row['filename'])));
        $filename = trim(substr($filename ?: 'download', 0, 180), '. ');
        if ($filename === '') {
            $filename = 'download';
        }
        $mime = (string)$row['mimetype'];
        if (!preg_match('~\A[a-zA-Z0-9][a-zA-Z0-9.+_-]*/[a-zA-Z0-9][a-zA-Z0-9.+_-]*\z~D', $mime)) {
            $mime = 'application/octet-stream';
        }
        return ['stream' => $stream, 'size' => $size, 'filename' => $filename, 'mimetype' => $mime];
    }
}
