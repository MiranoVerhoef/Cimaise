<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\AlbumLayoutService;
use App\Support\Database;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class AlbumLayoutController extends BaseController
{
    public function __construct(private readonly Database $db, private readonly Twig $view)
    {
        parent::__construct();
    }

    private function images(int $albumId): array
    {
        $images = $this->db->query('SELECT id, width, height, alt_text, caption
            FROM images WHERE album_id = ? ORDER BY sort_order, id', [$albumId])->fetchAll();
        foreach ($images as &$image) {
            $image['preview'] = '/admin/media/images/' . $image['id'] . '/variants/sm.jpg';
        }
        unset($image);
        return $images;
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $album = $this->db->query('SELECT id, title, slug FROM albums WHERE id = ?', [(int) $args['id']])->fetch();
        if (!$album) {
            return $response->withStatus(404);
        }
        $service = new AlbumLayoutService($this->db);
        $images = $this->images((int) $album['id']);
        return $this->view->render($response->withHeader('Cache-Control', 'no-store'), 'admin/album_layout.twig', [
            'album' => $album,
            'layout_state' => $service->state((int) $album['id'], array_map('intval', array_column($images, 'id'))),
            'layout_history' => $service->history((int) $album['id']),
            'layout_images' => $images,
        ]);
    }

    /**
     * @param array<string, string> $args
     */
    public function save(Request $request, Response $response, array $args): Response
    {
        $response = $response->withHeader('Cache-Control', 'private, no-store');
        if (!$this->validateCsrf($request)) {
            return $this->jsonResponse($response, ['error' => trans('admin.flash.csrf_invalid')], 403);
        }
        $albumId = (int) $args['id'];
        if ($this->db->query('SELECT 1 FROM albums WHERE id = ?', [$albumId])->fetchColumn() === false) {
            return $this->jsonResponse($response, ['error' => trans('admin.flash.album_not_found')], 404);
        }

        $body = (array) $request->getParsedBody();
        $revision = $body['revision'] ?? null;
        $action = $body['action'] ?? null;
        $layout = $body['layout'] ?? null;
        $service = new AlbumLayoutService($this->db);
        if (!is_int($revision) || $revision < 0 || !is_string($action)) {
            return $this->invalidLayout($response);
        }

        if ($action === 'restore') {
            $version = $body['version'] ?? null;
            if (!is_array($version) || !is_int($version['revision'] ?? null) || !is_string($version['kind'] ?? null)) {
                return $this->invalidLayout($response);
            }
            $layout = $service->snapshot($albumId, $version['revision'], $version['kind']);
            if ($layout === null) {
                return $this->jsonResponse($response, ['error' => 'This layout version is no longer available.'], 404);
            }
        }
        if ($action !== 'default' && !is_array($layout)) {
            return $this->invalidLayout($response);
        }

        $imageIds = $action === 'default' ? null : array_map('intval', $this->db
            ->query('SELECT id FROM images WHERE album_id = ?', [$albumId])
            ->fetchAll(\PDO::FETCH_COLUMN));
        $savedLayout = null;
        try {
            $revision = $service->save($albumId, $revision, $action === 'default' ? null : $layout, $action, $imageIds, $savedLayout);
        } catch (InvalidArgumentException | JsonException) {
            return $this->invalidLayout($response);
        } catch (\RuntimeException $error) {
            return match ($error->getCode()) {
                404 => $this->jsonResponse($response, ['error' => trans('admin.flash.album_not_found')], 404),
                409 => $this->jsonResponse($response, ['error' => trans('admin.layout.stale')], 409),
                default => throw $error,
            };
        }

        return $this->jsonResponse($response, [
            'ok' => true,
            'revision' => $revision,
            'layout' => $savedLayout,
            'history' => $service->history($albumId),
        ]);
    }

    private function invalidLayout(Response $response): Response
    {
        return $this->jsonResponse($response, ['error' => trans('admin.layout.invalid_layout')], 422);
    }
}
