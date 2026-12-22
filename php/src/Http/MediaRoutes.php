<?php
declare(strict_types=1);

namespace Tds\Ext\WebsiteCms\Http;

use Closure;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Slim\App;
use Tds\Ext\WebsiteCms\Domain\CmsRepository;
use Tds\Ext\WebsiteCms\Support\MediaFile;
use Tds\Frontend\Contract\CacheEvent;
use Tds\Frontend\Contract\ModuleHttp;
use Tds\Frontend\Contract\UserContext;

/**
 * The image routes (2026-12-22): upload, list, preview and delete in the panel,
 * and the public read the landing page's server proxies to its visitors.
 *
 * A block points at an image by its `media_key`. The public routes serve the
 * default site only and fail soft, like `/content/landing`; they sit behind the
 * site key (`siteKeyRoutes()`), because only the landing page's server calls
 * them, never a visitor's browser.
 *
 * Kept out of `WebsiteCmsModule`, which owns the wiring; the module hands in
 * how a public request resolves its site and how a change reaches the cache.
 */
final class MediaRoutes
{
    use ModuleHttp;

    private const KEY = '{key:[a-f0-9]{24}}';
    private const SITE = '{site:[a-z0-9-]+}';

    /**
     * @param Closure(ContainerInterface, CmsRepository): ?array $publicSite
     * @param Closure(ContainerInterface, array, list<CacheEvent>): array $fireCache
     */
    public function __construct(
        private readonly Closure $publicSite,
        private readonly Closure $fireCache,
    ) {
    }

    public function register(App $app, ?ContainerInterface $c): void
    {
        $publicSite = $this->publicSite;
        $fireCache = $this->fireCache;

        // --- public (site key, server to server) ------------------------------

        // Which images exist, so the site renders only logos that can load.
        $app->get('/content/media', function (Request $req, Response $res) use ($c, $publicSite): Response {
            try {
                $repo = $c->get(CmsRepository::class);
                $site = $publicSite($c, $repo);
                $media = [];
                foreach ($site === null ? [] : $repo->media((int) $site['id']) as $row) {
                    $media[(string) $row['media_key']] = ['mime' => (string) $row['mime_type']];
                }
                return self::json($res, ['media' => (object) $media]);
            } catch (\Throwable) {
                return self::json($res, ['media' => (object) []]);
            }
        });

        $app->get('/content/media/' . self::KEY, function (Request $req, Response $res, array $args) use ($c, $publicSite): Response {
            try {
                $repo = $c->get(CmsRepository::class);
                $site = $publicSite($c, $repo);
                $image = $site === null ? null : $repo->mediaWithContent((int) $site['id'], (string) $args['key']);
                return $image === null ? self::json($res, ['error' => 'Not found'], 404) : self::image($res, $image);
            } catch (\Throwable) {
                return self::json($res, ['error' => 'Not found'], 404);
            }
        });

        // --- panel ------------------------------------------------------------

        $app->get('/cms/sites/' . self::SITE . '/media', function (Request $req, Response $res, array $args) use ($c): Response {
            if (($deny = self::require($c->get(UserContext::class), 'website:read', $res)) !== null) {
                return $deny;
            }
            $repo = $c->get(CmsRepository::class);
            $site = $repo->findSite((string) $args['site']);
            if ($site === null) {
                return self::json($res, ['error' => 'Site not found'], 404);
            }
            return self::json($res, ['media' => array_map(self::meta(...), $repo->media((int) $site['id']))]);
        });

        // Multipart upload (field "file"). Every upload is a new key; replacing
        // a logo means uploading the new one and pointing the block at it.
        $app->post('/cms/sites/' . self::SITE . '/media', function (Request $req, Response $res, array $args) use ($c): Response {
            if (($deny = self::require($c->get(UserContext::class), 'website:write', $res)) !== null) {
                return $deny;
            }
            $file = $req->getUploadedFiles()['file'] ?? null;
            if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
                return self::json($res, ['error' => 'No valid file uploaded under "file"'], 400);
            }
            if ((int) $file->getSize() > MediaFile::MAX_BYTES) {
                return self::json($res, ['error' => 'File exceeds 1 MB'], 413);
            }
            $bytes = (string) $file->getStream();
            $mime = MediaFile::sniff($bytes);
            if ($mime === null) {
                return self::json($res, ['error' => 'Only PNG, JPEG, WebP or SVG without scripts are accepted'], 415);
            }
            $repo = $c->get(CmsRepository::class);
            $site = $repo->findSite((string) $args['site']);
            if ($site === null) {
                return self::json($res, ['error' => 'Site not found'], 404);
            }
            $key = MediaFile::newKey();
            $filename = MediaFile::sanitizeFilename((string) $file->getClientFilename());
            $repo->putMedia((int) $site['id'], $key, $filename, $mime, $bytes);
            return self::json($res, [
                'ok' => true,
                'media' => ['key' => $key, 'filename' => $filename, 'mime' => $mime, 'sizeBytes' => strlen($bytes)],
            ], 201);
        });

        // Deleting sends a `media` cache event, so no cached page keeps pointing
        // at an image that is gone.
        $app->delete('/cms/sites/' . self::SITE . '/media/' . self::KEY, function (Request $req, Response $res, array $args) use ($c, $fireCache): Response {
            if (($deny = self::require($c->get(UserContext::class), 'website:write', $res)) !== null) {
                return $deny;
            }
            $repo = $c->get(CmsRepository::class);
            $site = $repo->findSite((string) $args['site']);
            if ($site === null) {
                return self::json($res, ['error' => 'Site not found'], 404);
            }
            $key = (string) $args['key'];
            if (!$repo->deleteMedia((int) $site['id'], $key)) {
                return self::json($res, ['error' => 'Not found'], 404);
            }
            $cache = $fireCache($c, $site, [new CacheEvent('media', $key)]);
            return self::json($res, array_merge(['ok' => true], $cache));
        });

        // The panel's preview: the public route serves the default site only.
        $app->get('/cms/sites/' . self::SITE . '/media/' . self::KEY . '/file', function (Request $req, Response $res, array $args) use ($c): Response {
            if (($deny = self::require($c->get(UserContext::class), 'website:read', $res)) !== null) {
                return $deny;
            }
            $repo = $c->get(CmsRepository::class);
            $site = $repo->findSite((string) $args['site']);
            $image = $site === null ? null : $repo->mediaWithContent((int) $site['id'], (string) $args['key']);
            return $image === null ? self::json($res, ['error' => 'Not found'], 404) : self::image($res, $image);
        });
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function meta(array $row): array
    {
        return [
            'key' => (string) $row['media_key'],
            'filename' => (string) $row['filename'],
            'mime' => (string) $row['mime_type'],
            'sizeBytes' => (int) $row['size_bytes'],
            'createdAt' => (string) $row['created_at'],
        ];
    }

    /** @param array<string,mixed> $image */
    private static function image(Response $res, array $image): Response
    {
        $res->getBody()->write((string) $image['content']);
        $res = $res
            ->withHeader('Content-Type', (string) $image['mime_type'])
            ->withHeader('Content-Length', (string) strlen((string) $image['content']));
        foreach (MediaFile::HEADERS as $name => $value) {
            $res = $res->withHeader($name, $value);
        }
        return $res;
    }
}
