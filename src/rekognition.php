<?php
// Image moderation and automatic S3 tags for uploaded capsule attachments.

class RekognitionRejectedException extends RuntimeException
{
}

class RekognitionUnavailableException extends RuntimeException
{
}

function rekognition_analyze_attachment(string $storedPath, string $mime): void
{
    if (config('REKOGNITION_ENABLED', 'false') !== 'true') {
        return;
    }
    if (!str_starts_with($storedPath, 's3://')) {
        return;
    }

    $extension = strtolower(pathinfo($storedPath, PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png'], true)
        || !in_array($mime, ['image/jpeg', 'image/png'], true)) {
        return;
    }

    $bucket = storage_s3_bucket();
    if ($bucket === null) {
        throw new RekognitionUnavailableException('S3_BUCKET is not configured.');
    }
    $key = storage_s3_key($storedPath);

    try {
        $region = config('REKOGNITION_REGION', config('AWS_REGION'));
        if ($region === null) {
            throw new RuntimeException('REKOGNITION_REGION must be configured.');
        }
        $client = new Aws\Rekognition\RekognitionClient([
            'version' => 'latest',
            'region' => $region,
        ]);

        $moderationThreshold = max(0, min(100, config_int('REKOGNITION_MODERATION_CONFIDENCE', 75)));
        $moderation = $client->detectModerationLabels([
            'Image' => ['S3Object' => ['Bucket' => $bucket, 'Name' => $key]],
            'MinConfidence' => $moderationThreshold,
        ]);

        if (!empty($moderation['ModerationLabels'])) {
            storage_delete($storedPath);
            throw new RekognitionRejectedException(
                'This image was rejected by content moderation. Choose another image.'
            );
        }

        $maxLabels = max(1, min(1000, config_int('REKOGNITION_MAX_LABELS', 5)));
        $minConfidence = max(0, min(100, config_int('REKOGNITION_MIN_CONFIDENCE', 80)));
        $detected = $client->detectLabels([
            'Image' => ['S3Object' => ['Bucket' => $bucket, 'Name' => $key]],
            'MaxLabels' => $maxLabels,
            'MinConfidence' => $minConfidence,
        ]);

        $tags = [];
        foreach ($detected['Labels'] ?? [] as $label) {
            $name = strtolower(trim((string) ($label['Name'] ?? '')));
            $name = preg_replace('/\s+/', '_', $name);
            $name = preg_replace('/[^a-z0-9_-]/', '', $name);
            if ($name !== '') {
                $tags[] = $name;
            }
        }
        $autoTags = substr(implode(',', $tags), 0, 256);

        storage_s3_client()->putObjectTagging([
            'Bucket' => $bucket,
            'Key' => $key,
            'Tagging' => [
                'TagSet' => [
                    ['Key' => 'ModerationStatus', 'Value' => 'APPROVED'],
                    ['Key' => 'AutoTags', 'Value' => $autoTags],
                ],
            ],
        ]);
    } catch (RekognitionRejectedException $e) {
        throw $e;
    } catch (Throwable $e) {
        try {
            storage_delete($storedPath);
        } catch (Throwable $cleanupError) {
            error_log('Could not remove an image after Rekognition failed: ' . $cleanupError->getMessage());
        }
        throw new RekognitionUnavailableException(
            'Image moderation is temporarily unavailable. Please try again later.',
            0,
            $e
        );
    }
}
