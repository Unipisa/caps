<?php
declare(strict_types=1);

namespace App\Controller;

use App\Authentication\FileAccess;
use App\Service\Analytics\FileDownloads;
use Cake\Controller\Controller;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;
use Cake\Http\StreamFactory;
use Cake\Http\Exception\HttpException;
use Throwable;

final class AnalyticsFilesController extends Controller
{
    public function download(string $kind, string $id): Response
    {
        if ($this->request->getMethod() !== 'GET') {
            return $this->error(405)->withHeader('Allow', 'GET');
        }
        if ($this->request->getUri()->getPath() !== '/api/files/' . $kind . '/' . $id
            || !ctype_digit($id) || (int)$id < 1 || (string)(int)$id !== $id) {
            return $this->error(404);
        }
        try {
            $status = FileAccess::status($this->request);
            if ($status !== 200) {
                $response = $this->error($status);
                return $status === 401 ? $response->withHeader('WWW-Authenticate', 'Bearer') : $response;
            }
            $file = (new FileDownloads(ConnectionManager::get('default')))->fetch($kind, (int)$id);
            return $this->response->withBody((new StreamFactory())->createStreamFromResource($file['stream']))
                ->withHeader('Content-Type', $file['mimetype'])
                ->withHeader('Content-Length', (string)$file['size'])
                ->withDownload($file['filename'])
                ->withHeader('Cache-Control', 'no-store, private')->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Referrer-Policy', 'no-referrer')->withHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        } catch (HttpException $e) {
            return $this->error($e->getCode());
        } catch (Throwable) {
            return $this->error(500);
        }
    }

    private function error(int $status): Response
    {
        return $this->response->withStatus($status)->withType('application/json')
            ->withHeader('Cache-Control', 'no-store')->withStringBody(json_encode(['error' => $status]));
    }
}
