<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Controller\Resource;

use Netgen\RemoteMedia\API\Factory\FileHash as FileHashFactoryInterface;
use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Upload\FileStruct;
use Netgen\RemoteMedia\API\Upload\ResourceStruct;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\Exception\RemoteResourceExistsException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

use function fclose;
use function filesize;
use function fopen;
use function fread;
use function fseek;
use function implode;
use function in_array;
use function is_array;
use function is_file;
use function is_readable;
use function is_string;
use function mb_strlen;
use function preg_match;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;

use const SEEK_END;

final class Upload extends AbstractController
{
    /**
     * Highest number of characters the folder and the file name of an upload
     * can have together.
     *
     * The remote ID of the uploaded resource is built out of them, as
     * "<type>|<resource type>|<folder>/<file name>", and is stored in a column
     * of 255 characters. The rest is kept for the longest prefix
     * ("authenticated|image|") and for what the provider can add to the name
     * (the suffix of unique file names, the appended extension).
     *
     * The upload panel checks the same limit before it sends a file.
     */
    public const MAX_PATH_LENGTH = 220;

    private FileHashFactoryInterface $fileHashFactory;

    private TranslatorInterface $translator;

    public function __construct(
        ProviderInterface $provider,
        FileHashFactoryInterface $fileHashFactory,
        TranslatorInterface $translator,
    ) {
        parent::__construct($provider);

        $this->fileHashFactory = $fileHashFactory;
        $this->translator = $translator;
    }

    public function __invoke(Request $request): Response
    {
        if (!$request->files->has('file')) {
            return $this->createErrorResponse(
                $this->translator->trans(
                    'ngrm.edit.vue.upload.error.missing_file',
                    [],
                    'ngremotemedia',
                ),
            );
        }

        $uploadContext = $request->request->all()['upload_context'] ?? [];
        $uploadContext = is_array($uploadContext) ? $uploadContext : [];

        $folderPath = $request->request->get('folder');
        $folder = is_string($folderPath) && !in_array($folderPath, ['', 'null', 'undefined', '(root)'], true)
            ? Folder::fromPath($folderPath)
            : null;

        $visibility = $request->request->get('visibility', RemoteResource::VISIBILITY_PUBLIC);

        if (!in_array($visibility, RemoteResource::SUPPORTED_VISIBILITIES, true)) {
            return $this->createErrorResponse(
                $this->translator->trans(
                    'ngrm.edit.vue.upload.error.invalid_visibility',
                    [
                        '%visibility%' => $visibility,
                        '%supported_visibilities%' => implode('", "', $this->provider->getSupportedVisibilities()),
                    ],
                    'ngremotemedia',
                ),
            );
        }

        /** @var UploadedFile $file */
        $file = $request->files->get('file');

        if (!$file->isFile()) {
            return $this->createErrorResponse(
                $this->translator->trans(
                    'ngrm.edit.vue.upload.error.file_upload_failed',
                    [],
                    'ngremotemedia',
                ),
            );
        }

        $fileStruct = FileStruct::fromUploadedFile($file);

        $filename = $request->request->get('filename');
        $path = ($folder instanceof Folder ? $folder->getPath() . '/' : '')
            . (is_string($filename) && $filename !== '' ? $filename : $fileStruct->getOriginalFilename());

        if (mb_strlen($path) > self::MAX_PATH_LENGTH) {
            return $this->createErrorResponse(
                $this->translator->trans(
                    'ngrm.edit.vue.upload.error.name_too_long',
                    [
                        '%length%' => mb_strlen($path),
                        '%max%' => self::MAX_PATH_LENGTH,
                    ],
                    'ngremotemedia',
                ),
            );
        }

        $md5 = $this->fileHashFactory->createHash($file->getRealPath());

        $resourceType = $this->isEncryptedPdf($file) ? 'raw' : 'auto';
        $resourceStruct = new ResourceStruct(
            $fileStruct,
            $resourceType,
            $folder,
            $visibility,
            $request->request->get('filename'),
            $request->request->getBoolean('overwrite'),
            $request->request->getBoolean('overwrite'),
            null,
            null,
            [],
            $uploadContext,
            $request->request->getBoolean('hide_filename'),
        );

        try {
            $resource = $this->provider->upload($resourceStruct);
            $httpCode = 200;
        } catch (RemoteResourceExistsException $e) {
            $resource = $e->getRemoteResource();
            $httpCode = $resource->getMd5() === $md5 ? 200 : 409;
        }

        return new JsonResponse($this->formatResource($resource), $httpCode);
    }

    /**
     * The message is returned as JSON, so the interface can show it also when
     * the kernel is not in debug mode.
     */
    private function createErrorResponse(string $message): JsonResponse
    {
        return new JsonResponse(['detail' => $message], Response::HTTP_BAD_REQUEST);
    }

    private function isEncryptedPdf(UploadedFile $file): bool
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'pdf') {
            return false;
        }

        $path = (string) $file->getRealPath();
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return false;
        }

        $fp = @fopen($path, 'r');
        if ($fp === false) {
            return false;
        }

        $fileSize = filesize($path);

        if ($fileSize !== false && $fileSize <= 20480) {
            $content = (string) fread($fp, $fileSize);
        } else {
            $head = (string) fread($fp, 4096);

            @fseek($fp, -16384, SEEK_END);
            $tail = (string) fread($fp, 16384);

            $content = $head . $tail;
        }

        fclose($fp);

        if (strpos($content, '%PDF-') !== 0) {
            return false;
        }

        $eofPos = strrpos($content, '%%EOF');
        if ($eofPos !== false) {
            $content = substr($content, 0, $eofPos + 5);
        }

        return (bool) preg_match('/\/(?:Encrypt)\s+(\d+|<<)/m', $content);
    }
}
