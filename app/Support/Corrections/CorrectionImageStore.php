<?php

namespace App\Support\Corrections;

use App\Models\Correction;
use finfo;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The one picture of a correction: what a file must be to be accepted, where it is kept and when it is deleted.
 *
 * - Accepted: PNG, JPEG and WebP up to {@see self::MAX_BYTES}. The type is read from the CONTENT twice (the fileinfo
 *   extension and the image header through getimagesize(), which needs no image library), and both must agree and be on
 *   the list. The name or type the browser sent is never trusted, so an SVG or a script renamed to `.png` is refused,
 *   and so is a GIF.
 * - Kept: on the PRIVATE `local` disk (storage/app/private, outside the web root) as `corrections/<app id>/<40 random
 *   hex>.<ext>`. The extension comes from the checked content. The original name is never stored or used.
 * - Deleted: AFTER the database commit (a rolled back change must keep its file) when a picture is replaced or removed
 *   or when the correction is deleted. A file written for a change that then fails is removed again.
 * - Served: only through CorrectionImageController, never from a public URL.
 *
 * Nothing here is audited by itself: the picture's columns are saved through the model, so
 * App\Observers\CorrectionObserver records the add, the replace and the removal.
 */
final class CorrectionImageStore
{
    public const DISK = 'local';

    /** The largest picture accepted, in bytes (5 MB). */
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MESSAGE_MISSING = 'Elige una imagen para subir.';

    public const MESSAGE_NOT_VALID = 'El archivo no es válido. Elige otra imagen.';

    public const MESSAGE_NOT_AN_IMAGE = 'El archivo no es una imagen PNG, JPEG o WebP.';

    public const MESSAGE_TOO_BIG = 'La imagen no puede pesar más de 5 MB.';

    public const MESSAGE_SERVER_LIMIT = 'El archivo es demasiado grande para el servidor. Elige una imagen más pequeña.';

    /** The image types accepted: the header type, its MIME type and the extension it is stored with. */
    private const TYPES = [
        IMAGETYPE_PNG => ['image/png', 'png'],
        IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
        IMAGETYPE_WEBP => ['image/webp', 'webp'],
    ];

    /**
     * Why a value cannot be stored as the picture of a correction, in Spanish for the person; null when it can.
     */
    public function problem(mixed $file): ?string
    {
        if (! $file instanceof UploadedFile) {
            return self::MESSAGE_NOT_VALID;
        }

        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return self::MESSAGE_SERVER_LIMIT;
        }

        if (! $file->isValid() || $file->getRealPath() === false) {
            return self::MESSAGE_NOT_VALID;
        }

        $size = $file->getSize();
        if ($size === false || $size < 1) {
            return self::MESSAGE_NOT_AN_IMAGE;
        }

        if ($size > self::MAX_BYTES) {
            return self::MESSAGE_TOO_BIG;
        }

        return $this->inspect($file) === null ? self::MESSAGE_NOT_AN_IMAGE : null;
    }

    /**
     * What is wrong with the `image` a request sent, in Spanish for the person; null when it is fine. A missing picture
     * is a problem only when one is required (adding it later), not when it is optional (adding a correction).
     */
    public function requestProblem(Request $request, bool $required): ?string
    {
        $value = $request->file('image') ?? $request->input('image');

        if ($value === null || $value === '') {
            return $required ? self::MESSAGE_MISSING : null;
        }

        return $this->problem($value);
    }

    /**
     * Writes the file to the private disk under a random name and returns where and what it is.
     *
     * @return array{path: string, mime: string}
     *
     * @throws InvalidArgumentException when the file is not an accepted picture
     * @throws RuntimeException when the disk cannot write it
     */
    public function put(UploadedFile $file, int $appId): array
    {
        $problem = $this->problem($file);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        [$mime, $extension] = $this->inspect($file) ?? throw new InvalidArgumentException(self::MESSAGE_NOT_AN_IMAGE);
        $stored = Storage::disk(self::DISK)->putFileAs('corrections/'.$appId, $file, bin2hex(random_bytes(20)).'.'.$extension);

        if (! is_string($stored) || $stored === '') {
            throw new RuntimeException('The picture could not be written to the private disk.');
        }

        return ['path' => $stored, 'mime' => $mime];
    }

    /**
     * Gives the correction this picture (the first one or a replacement) and saves it through the model, so the audit
     * log records it. The old file is deleted after the commit. Returns true when it replaced an earlier picture.
     *
     * `$newPath` is set to the file just written, so a caller that wraps this in a transaction can remove it again
     * with {@see self::forgetNow()} if the transaction later fails. When the save itself fails the file is already gone.
     */
    public function attach(Correction $correction, UploadedFile $file, ?string &$newPath = null): bool
    {
        $stored = $this->put($file, (int) $correction->app_id);
        $newPath = $stored['path'];
        $old = $correction->image_path;

        try {
            $correction->image_path = $stored['path'];
            $correction->image_mime = $stored['mime'];
            $correction->save();
        } catch (Throwable $e) {
            $this->forgetNow($stored['path']);
            $newPath = null;

            throw $e;
        }

        $this->forgetAfterCommit($old);

        return is_string($old) && $old !== '';
    }

    /** Removes the picture of a correction: the columns are cleared through the model and the file is deleted after the commit. */
    public function detach(Correction $correction): void
    {
        $old = $correction->image_path;

        $correction->image_path = null;
        $correction->image_mime = null;
        $correction->save();

        $this->forgetAfterCommit($old);
    }

    /** Deletes a file once the current database transaction has committed (at once when there is none); a rollback keeps it. */
    public function forgetAfterCommit(?string $path): void
    {
        if (! is_string($path) || $path === '') {
            return;
        }

        DB::afterCommit(fn () => $this->forgetNow($path));
    }

    /** Deletes a file now. A disk that cannot delete it is reported, never thrown: the request has already succeeded. */
    public function forgetNow(string $path): void
    {
        try {
            if ($this->isOurs($path)) {
                Storage::disk(self::DISK)->delete($path);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The picture of a correction as an inline response, or null when it has none or the file is gone. */
    public function response(Correction $correction): ?StreamedResponse
    {
        return $this->fileResponse($correction->image_path, $correction->image_mime, 'correccion-'.$correction->getKey());
    }

    /**
     * A picture this class stored, as an inline response named `<name>.<extension>`, or null when the path is not one of
     * ours, the type is not an accepted picture or the file is gone. Used by corrections and Gestión IA requests (G3).
     */
    public function fileResponse(?string $path, ?string $mime, string $name): ?StreamedResponse
    {
        if (! is_string($path) || ! $this->isOurs($path) || ! in_array($mime, array_column(self::TYPES, 0), true)) {
            return null;
        }

        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($path)) {
            return null;
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);

        return $disk->response($path, $name.'.'.$extension, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    /** Only paths this class wrote: inside `corrections/`, no way up the tree. */
    private function isOurs(string $path): bool
    {
        return str_starts_with($path, 'corrections/') && ! str_contains($path, '..') && ! str_contains($path, '\\');
    }

    /**
     * The MIME type and extension of an accepted picture, or null. The fileinfo type and the type in the image header
     * must name the same accepted format.
     *
     * @return array{0: string, 1: string}|null
     */
    private function inspect(UploadedFile $file): ?array
    {
        $path = $file->getRealPath();
        if ($path === false) {
            return null;
        }

        $header = @getimagesize($path);
        if (! is_array($header) || ($header[0] ?? 0) < 1 || ($header[1] ?? 0) < 1 || ! isset(self::TYPES[$header[2] ?? 0])) {
            return null;
        }

        [$mime, $extension] = self::TYPES[$header[2]];
        $detected = (new finfo(FILEINFO_MIME_TYPE))->file($path);

        return $detected === $mime ? [$mime, $extension] : null;
    }
}
