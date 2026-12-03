<?php
// Attachment storage. S3 is used when S3_BUCKET is configured; local disk remains
// available for development without AWS credentials.

function storage_s3_bucket(): ?string
{
    return config('S3_BUCKET');
}

function storage_s3_client(): Aws\S3\S3Client
{
    static $client = null;
    if ($client === null) {
        $region = config('AWS_REGION');
        if ($region === null) {
            throw new RuntimeException('AWS_REGION must be configured when S3_BUCKET is set.');
        }
        $client = new Aws\S3\S3Client([
            'version' => 'latest',
            'region' => $region,
        ]);
    }
    return $client;
}

function storage_s3_key(string $storedName): string
{
    $withoutScheme = substr($storedName, strlen('s3://'));
    $bucket = storage_s3_bucket();
    if ($bucket !== null && str_starts_with($withoutScheme, $bucket . '/')) {
        return substr($withoutScheme, strlen($bucket) + 1);
    }
    return $withoutScheme;
}

function storage_save(array $uploadedFile, string $extension): string
{
    $storedName = bin2hex(random_bytes(16)) . ($extension !== '' ? '.' . $extension : '');
    $bucket = storage_s3_bucket();

    if ($bucket !== null) {
        $key = 'uploads/' . $storedName;
        $contentType = mime_content_type($uploadedFile['tmp_name']) ?: 'application/octet-stream';

        storage_s3_client()->putObject([
            'Bucket'      => $bucket,
            'Key'         => $key,
            'SourceFile'  => $uploadedFile['tmp_name'],
            'ContentType' => $contentType,
        ]);

        return 's3://' . $key;
    }

    $target = upload_dir() . '/' . $storedName;
    if (!move_uploaded_file($uploadedFile['tmp_name'], $target)) {
        throw new RuntimeException('Failed to store uploaded file.');
    }

    return $storedName;
}

function storage_delete(?string $storedName): void
{
    if ($storedName === null || $storedName === '') {
        return;
    }

    if (str_starts_with($storedName, 's3://')) {
        $bucket = storage_s3_bucket();
        if ($bucket === null) {
            throw new RuntimeException('S3_BUCKET must be configured to delete this attachment.');
        }
        storage_s3_client()->deleteObject([
            'Bucket' => $bucket,
            'Key' => storage_s3_key($storedName),
        ]);
        return;
    }

    // basename() prevents local paths from escaping the upload folder.
    $path = upload_dir() . '/' . basename($storedName);
    if (is_file($path)) {
        unlink($path);
    }
}

function storage_stream(string $storedName, string $mime, string $downloadName, string $disposition): void
{
    if (str_starts_with($storedName, 's3://')) {
        $bucket = storage_s3_bucket();
        if ($bucket === null) {
            throw new RuntimeException('S3_BUCKET must be configured to read this attachment.');
        }

        $asciiName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $downloadName);
        $contentDisposition = sprintf(
            '%s; filename="%s"; filename*=UTF-8\'\'%s',
            $disposition,
            $asciiName,
            rawurlencode($downloadName)
        );
        $client = storage_s3_client();
        $command = $client->getCommand('GetObject', [
            'Bucket' => $bucket,
            'Key' => storage_s3_key($storedName),
            'ResponseContentType' => $mime,
            'ResponseContentDisposition' => $contentDisposition,
        ]);
        $request = $client->createPresignedRequest($command, '+5 minutes');
        redirect((string) $request->getUri());
    }

    $path = upload_dir() . '/' . basename($storedName);
    if (!is_file($path)) {
        abort(404);
    }

    $asciiName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $downloadName);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header(sprintf(
        'Content-Disposition: %s; filename="%s"; filename*=UTF-8\'\'%s',
        $disposition,
        $asciiName,
        rawurlencode($downloadName)
    ));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
}

// Absolute path of the local upload folder. Relative paths start at the project root.
function upload_dir(): string
{
    $dir = config('UPLOAD_DIR', 'storage/uploads');
    $isAbsolute = str_starts_with($dir, '/')
        || str_starts_with($dir, '\\')
        || (strlen($dir) >= 3
            && $dir[1] === ':'
            && ($dir[2] === '/' || $dir[2] === '\\'));
    if (!$isAbsolute) {
        $dir = ROOT_DIR . '/' . $dir;
    }

    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    return rtrim($dir, '/\\\\');
}
