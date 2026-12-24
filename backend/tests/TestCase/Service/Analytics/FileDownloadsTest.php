<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Analytics;

use App\Service\Analytics\FileDownloads;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\Http\Exception\HttpException;
use PHPUnit\Framework\TestCase;

final class FileDownloadsTest extends TestCase
{
    public function testBoundedFileRead(): void
    {
        $db = new Connection(['driver' => Sqlite::class, 'database' => ':memory:']);
        $db->execute('CREATE TABLE documents (id INTEGER PRIMARY KEY, filename TEXT, mimetype TEXT, data BLOB)');
        $db->execute("INSERT INTO documents VALUES (1,'../report.pdf','application/pdf',X'0001FF'),(2,'empty','invalid',X''),(3,NULL,NULL,NULL)");
        $db->execute("INSERT INTO documents VALUES (4,'large','application/octet-stream',zeroblob(52428801))");
        $files = new FileDownloads($db);
        $file = $files->fetch('documents', 1);
        self::assertSame("\x00\x01\xff", stream_get_contents($file['stream']));
        fclose($file['stream']);
        self::assertSame('report.pdf', $file['filename']);
        self::assertSame('application/pdf', $file['mimetype']);
        self::assertSame(3, $file['size']);
        $file = $files->fetch('documents', 2);
        self::assertSame(0, $file['size']);
        self::assertSame('application/octet-stream', $file['mimetype']);
        fclose($file['stream']);
        foreach ([['documents',3,404],['documents',99,404],['users',1,404],['documents',4,413]] as [$kind,$id,$status]) {
            try {
                $files->fetch($kind, $id);
                self::fail('Expected file refusal');
            } catch (HttpException $e) {
                self::assertSame($status, $e->getCode());
            }
        }
    }
}
