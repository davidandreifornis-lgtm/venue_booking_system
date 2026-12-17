<?php

require_once __DIR__ . '/Database.php';

/**
 * The company logo. An Administrator uploads a JPEG or PNG in Settings; it is stored in dbo.BrandingAssets and used on
 * the PDF report. With no upload (or before migration 20 is applied) the default logo in /assets is used, so nothing
 * ever breaks. Uploading again replaces it, "reset" goes back to the default.
 */
class BrandingService
{
    public const MAX_BYTES = 2 * 1024 * 1024;       // 2 MB
    public const MAX_SIDE = 4000;                   // pixels
    private const KEY = 'logo';

    private static function defaultPath(): string
    {
        return dirname(__DIR__, 2) . '/assets/logo-ameuropharma.jpg';
    }

    private static function tableExists(PDO $pdo): bool
    {
        return (bool)$pdo->query("SELECT OBJECT_ID(N'dbo.BrandingAssets', N'U')")->fetchColumn();
    }

    /** The row for the uploaded logo, or null. @return array<string,mixed>|null */
    private static function row(bool $withData): ?array
    {
        try {
            $pdo = Database::pdo();
            if (!self::tableExists($pdo)) {
                return null;
            }
            $cols = 'ContentType, FileName, Width, Height, UpdatedAt, UpdatedByUserId' . ($withData ? ', Data' : ', DATALENGTH(Data) AS Size');
            $st = $pdo->prepare("SELECT {$cols} FROM dbo.BrandingAssets WHERE AssetKey = ?");
            $st->bindValue(1, self::KEY);
            $st->execute();
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if ($r && $withData && is_resource($r['Data'])) {
                $r['Data'] = stream_get_contents($r['Data']);
            }
            return $r ?: null;
        } catch (Throwable $e) {
            error_log('BrandingService row failed: ' . $e->getMessage());
            return null;
        }
    }

    /** Bytes of the logo to use right now (uploaded, else the default). Empty string if even the default is missing. */
    public static function logoBytes(): string
    {
        $r = self::row(true);
        if ($r && is_string($r['Data']) && $r['Data'] !== '') {
            return $r['Data'];
        }
        $d = self::defaultPath();
        return is_file($d) ? (string)file_get_contents($d) : '';
    }

    /** Content type of what logoBytes() returns. */
    public static function contentType(): string
    {
        $r = self::row(false);
        if ($r) {
            return (string)$r['ContentType'];
        }
        return 'image/jpeg';
    }

    /** Describes the current logo for the Settings page. */
    public static function info(): array
    {
        $r = self::row(false);
        if (!$r) {
            return ['custom' => false, 'contentType' => 'image/jpeg', 'fileName' => basename(self::defaultPath()), 'width' => null, 'height' => null, 'size' => null, 'updatedAt' => null];
        }
        $ts = $r['UpdatedAt'] instanceof DateTimeInterface ? $r['UpdatedAt']->format('Y-m-d H:i:s') : (string)$r['UpdatedAt'];
        return [
            'custom' => true, 'contentType' => $r['ContentType'], 'fileName' => $r['FileName'],
            'width' => (int)$r['Width'], 'height' => (int)$r['Height'], 'size' => (int)$r['Size'],
            'updatedAt' => preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $ts, $m) ? $m[1] . 'T' . $m[2] . 'Z' : $ts,
        ];
    }

    /**
     * Validate and store an uploaded logo.
     * @param string $base64 raw base64 or a data: URL
     * @return array describing the stored logo
     */
    public static function save(string $base64, ?string $fileName, ?int $userId): array
    {
        if (preg_match('#^data:[^;,]+;base64,#i', $base64)) {
            $base64 = substr($base64, strpos($base64, ',') + 1);
        }
        $bytes = base64_decode(preg_replace('/\s+/', '', $base64) ?? '', true);
        if ($bytes === false || $bytes === '') {
            Response::error('The logo file could not be read. Choose a PNG or JPEG image.', 422);
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            Response::error('The logo is too large. Keep it under 2 MB.', 422);
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            Response::error('Only PNG or JPEG images can be used as the logo.', 422);
        }
        [$w, $h] = $info;
        if ($w < 16 || $h < 16 || $w > self::MAX_SIDE || $h > self::MAX_SIDE) {
            Response::error('The logo must be between 16 and ' . self::MAX_SIDE . ' pixels on each side.', 422);
        }
        $type = $info[2] === IMAGETYPE_PNG ? 'image/png' : 'image/jpeg';
        $name = $fileName !== null ? substr(preg_replace('/[^\w .\-()]+/u', '_', basename($fileName)) ?? '', 0, 200) : null;

        $pdo = Database::pdo();
        if (!self::tableExists($pdo)) {
            Response::error('Run database/20_branding.sql first, then upload the logo again.', 409);
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM dbo.BrandingAssets WHERE AssetKey = ?')->execute([self::KEY]);
            $ins = $pdo->prepare('INSERT INTO dbo.BrandingAssets (AssetKey, ContentType, FileName, Width, Height, Data, UpdatedByUserId) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $ins->bindValue(1, self::KEY);
            $ins->bindValue(2, $type);
            $ins->bindValue(3, $name);
            $ins->bindValue(4, $w, PDO::PARAM_INT);
            $ins->bindValue(5, $h, PDO::PARAM_INT);
            $ins->bindParam(6, $bytes, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
            $ins->bindValue(7, $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $ins->execute();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return self::info();
    }

    /** Go back to the default logo. */
    public static function reset(): array
    {
        try {
            $pdo = Database::pdo();
            if (self::tableExists($pdo)) {
                $pdo->prepare('DELETE FROM dbo.BrandingAssets WHERE AssetKey = ?')->execute([self::KEY]);
            }
        } catch (Throwable $e) {
            error_log('BrandingService reset failed: ' . $e->getMessage());
        }
        return self::info();
    }
}
