# Amazon S3 и Rekognition

Приложение отправляет новые вложения в S3, если задан S3_BUCKET. Если переменная
пуста, файлы сохраняются локально, а Rekognition пропускается. Это сохраняет
возможность локальной разработки без AWS.

AWS SDK использует стандартную цепочку учётных данных. На EC2 назначьте приложению
IAM-роль; ключи доступа не нужно добавлять в .env. Задайте AWS_REGION,
S3_BUCKET и, при необходимости, S3_PREFIX. Для анализа задайте
REKOGNITION_ENABLED=true и регион Rekognition в REKOGNITION_REGION.

Сканируются только JPEG и PNG. Сначала DetectModerationLabels проверяет изображение.
Если обнаружена метка с уверенностью не ниже REKOGNITION_MODERATION_CONFIDENCE,
объект удаляется из S3 и загрузка отклоняется. Иначе DetectLabels получает до
REKOGNITION_MAX_LABELS меток с уверенностью от REKOGNITION_MIN_CONFIDENCE.
Приложение записывает их в теги S3 AutoTags вместе с ModerationStatus=APPROVED.
Если сервис недоступен или результат не удалось записать, приложение удаляет объект
и не создаёт капсулу.

Минимально необходимые действия для IAM-роли:

    {
      "Version": "2012-10-17",
      "Statement": [
        {
          "Effect": "Allow",
          "Action": [
            "s3:PutObject",
            "s3:GetObject",
            "s3:DeleteObject",
            "s3:PutObjectTagging"
          ],
          "Resource": "arn:aws:s3:::YOUR_BUCKET/YOUR_PREFIX/*"
        },
        {
          "Effect": "Allow",
          "Action": [
            "rekognition:DetectModerationLabels",
            "rekognition:DetectLabels"
          ],
          "Resource": "*"
        }
      ]
    }

Замените YOUR_BUCKET и YOUR_PREFIX значениями конфигурации приложения и ограничьте
S3-доступ этим префиксом. Регион бакета должен совпадать с регионом Rekognition.
