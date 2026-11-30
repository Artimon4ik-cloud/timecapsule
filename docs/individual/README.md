# Индивидуальная работа — внедрение AWS KMS в TimeCapsule

**Студент:** Герганов Артём  
**Группа:** IA2404  
**Специальность:** Прикладная информатика  
**Вариант:** B (продвинутый уровень)  
**Сервис:** AWS Key Management Service (KMS)  
**Регион:** eu-central-1 (Frankfurt)  
**Репозиторий:** [TimeCapsule](https://github.com/Artimon4ik-cloud/timecapsule)

## Цель работы

Изучить AWS KMS и внедрить защиту текстовых сообщений капсул на уровне приложения. Проверить, что прямое чтение базы данных не раскрывает содержимое новых капсул, а после открытия пользователь получает исходный текст. Проверить поведение приложения при недостатке разрешений и обосновать стоимость решения.

## B1. Проблема

TimeCapsule позволяет создать сообщение, которое станет доступно после заданной даты. До внедрения KMS ограничение действовало только в интерфейсе: PHP скрывал сообщение закрытой капсулы, но PostgreSQL хранил его в открытом виде. Человек с доступом на чтение таблицы мог узнать текст, не дожидаясь открытия.

Для проверки была создана закрытая капсула `KMS Security Test Before`.

![Закрытая капсула до изменений](screenshots/01-before-kms-website.png)

Через PowerShell было выполнено подключение по SSH к Bastion, затем через клиент psql — к RDS PostgreSQL. PowerShell здесь служит терминалом, а не инструментом шифрования.

```sql
SELECT id, title, message, open_at, opened_at
FROM capsules
WHERE title = 'KMS Security Test Before';
```

![Исходный текст в БД](screenshots/02-before-kms-database.png)

Запись ID 20 содержала читаемое сообщение `This is a confidential message that must remain secret until the capsule opens.` Поле `opened_at` было NULL. Следовательно, ограничение интерфейса не защищало текст при прямом чтении БД.

**Метрика:** доля тестовых сообщений, исходный текст которых можно прочитать непосредственно в поле `message`. До изменения — 1 из 1 (100%). Цель — 0 из 1 (0%) для новой капсулы. Это функциональная проверка на конкретных записях, а не статистическое исследование всех данных.

## B2. Внедрение AWS KMS

### Что такое AWS KMS

AWS Key Management Service — управляемый сервис создания и использования криптографических ключей. Он позволяет не хранить главный ключ шифрования в PHP-коде или базе данных. AWS управляет инфраструктурой хранения ключа, а приложение обращается к сервису через AWS SDK с разрешениями IAM.

В работе применяется envelope encryption (конвертное шифрование). KMS создаёт отдельный ключ данных для сообщения, а PHP шифрует сам текст локально алгоритмом AES-256-GCM. Главный KMS-ключ не передаётся приложению.

| Термин | Значение |
|---|---|
| KMS key | Главный управляемый ключ, защищающий ключи данных |
| Data key | 256-битный ключ для шифрования конкретного сообщения |
| GenerateDataKey | Возвращает открытый ключ данных и его зашифрованную копию |
| Decrypt | Восстанавливает ключ данных из зашифрованной копии |
| AES-256-GCM | Шифрование текста с проверкой его целостности |

Прямой вызов KMS Encrypt для симметричного ключа ограничен 4096 байтами, тогда как форма TimeCapsule допускает 5000 символов. Конвертное шифрование не накладывает этот лимит KMS на сам текст.

### Архитектура

![Архитектура индивидуальной работы](screenshots/architecture.png)

Пользователь обращается к Application Load Balancer, который направляет запрос к PHP на EC2 в Auto Scaling Group. PHP обращается к региональному AWS KMS и к RDS PostgreSQL. IAM-роль EC2 предоставляет разрешения. Lambda Opener в приватных подсетях обновляет `opened_at`, но не расшифровывает сообщения. При штатной эксплуатации её запускает EventBridge Scheduler; в эксперименте использован ручной запуск.

Схема показывает путь новой функции, а не все ресурсы предыдущих лабораторных. S3 для вложений, DynamoDB для сессий, SNS/SQS и Mailer остаются частью приложения.

### Создание ключа и настройка IAM

В AWS KMS создан симметричный customer managed key с назначением Encrypt and decrypt, источником AWS KMS и alias `timecapsule-dev-kms`. Регион Frankfurt, состояние Enabled. Для новых ресурсов использовалось соглашение имён TimeCapsule и теги `Project=timecapsule`, `Environment=dev`, `Lab=individual`.

<!-- Добавить проверенный и обезличенный скриншот 03-kms-key-created.png -->

Создана отдельная политика `timecapsule-dev-app-kms`, прикреплённая к роли `timecapsule-dev-ec2-s3-role`. Она разрешает только две операции над конкретным ключом:

```json
{
  "Version": "2012-10-17",
  "Statement": [{
    "Sid": "AllowTimeCapsuleEncryption",
    "Effect": "Allow",
    "Action": ["kms:GenerateDataKey", "kms:Decrypt"],
    "Resource": "arn:aws:kms:eu-central-1:<ACCOUNT_ID>:key/<KEY_ID>"
  }]
}
```

Идентификаторы заменены placeholders для публичного отчёта. [Политики IAM](https://console.aws.amazon.com/iam/home#/policies) — в консоли найти `timecapsule-dev-app-kms` (доступ требует входа в соответствующий аккаунт). Ключи доступа AWS в код не добавлялись: SDK использует временные учётные данные роли EC2. Политика ключа допускает выдачу прав через IAM.

<!-- Добавить проверенный и обезличенный скриншот 04-kms-iam-role.png -->

### Изменения в проекте

| Файл | Назначение изменения |
|---|---|
| [`src/encryption.php`](../../src/encryption.php) | Клиент KMS, шифрование и дешифрование |
| [`src/bootstrap.php`](../../src/bootstrap.php) | Подключение модуля шифрования |
| [`src/capsules.php`](../../src/capsules.php) | Шифрование перед INSERT |
| [`views/show.php`](../../views/show.php) | Дешифрование полного текста открытой капсулы |
| [`views/partials/capsule-card.php`](../../views/partials/capsule-card.php) | Дешифрование текста для краткого предпросмотра |
| [`.env.example`](../../.env.example) | Шаблон переменной KMS_KEY_ARN |

AWS SDK for PHP уже использовался в проекте. Схема БД не изменялась: поле `message` имеет тип TEXT и может хранить строку с зашифрованными данными.

### 1. Подключение к KMS

В `src/encryption.php` создаётся клиент SDK:

```php
$client = new KmsClient([
    'version' => 'latest',
    'region' => config('AWS_REGION', 'eu-central-1'),
]);
```

В `.env.example` добавлена строка `KMS_KEY_ARN=`. На сервере в `.env` указывается ARN созданного ключа. Реальный `.env` не публикуется.

В `src/bootstrap.php` модуль подключается до `capsules.php`:

```php
require __DIR__ . '/encryption.php';
require __DIR__ . '/capsules.php';
```

### 2. Шифрование сообщения

В функции `encrypt_message()` сначала запрашивается ключ данных:

```php
$result = encryption_kms_client()->generateDataKey([
    'KeyId' => config('KMS_KEY_ARN'),
    'KeySpec' => 'AES_256',
]);
$key = $result['Plaintext'];
$iv = random_bytes(12);
```

KMS возвращает открытый ключ данных (`Plaintext`) и его зашифрованную копию (`CiphertextBlob`). Случайный IV используется для AES-GCM. Открытый ключ нужен только во время операции в памяти PHP.

```php
$ciphertext = openssl_encrypt(
    $message, 'aes-256-gcm', $key,
    OPENSSL_RAW_DATA, $iv, $tag
);
if ($ciphertext === false) {
    throw new RuntimeException('Message encryption failed.');
}
```

Результат сохраняется в единой строке:

```php
return 'kms:v1:' . base64_encode(json_encode([
    'encrypted_key' => base64_encode($result['CiphertextBlob']),
    'iv' => base64_encode($iv),
    'tag' => base64_encode($tag),
    'ciphertext' => base64_encode($ciphertext),
], JSON_THROW_ON_ERROR));
```

`encrypted_key` — защищённый ключ данных; `iv` — случайное значение; `tag` — тег проверки целостности; `ciphertext` — зашифрованный текст. Base64 лишь переводит бинарные данные в текстовый формат, а не шифрует их. Префикс `kms:v1:` обозначает версию формата.

### 3. Сохранение в PostgreSQL

В `capsule_create()` файла `src/capsules.php` в массиве параметров INSERT вместо `$data['message']` используется:

```php
encrypt_message($data['message']),
```

Таким образом, шифрование происходит до выполнения SQL-запроса. При исключении KMS вставка не выполняется. Контроллер после успешной вставки публикует событие `capsule.sealed` в SNS, как в ЛР7.

### 4. Дешифрование сообщения

Функция `decrypt_message()` сначала проверяет префикс. Для старых записей без него возвращается исходный текст — это обратная совместимость, а не миграция старых сообщений.

```php
if (!str_starts_with($message, 'kms:v1:')) {
    return $message;
}
```

Затем функция декодирует JSON и Base64, проверяет структуру, длину IV (12 байт) и тега (16 байт). После этого вызывает KMS:

```php
$result = encryption_kms_client()->decrypt([
    'KeyId' => config('KMS_KEY_ARN'),
    'CiphertextBlob' => $encryptedKey,
]);
$plaintext = openssl_decrypt(
    $ciphertext, 'aes-256-gcm', $result['Plaintext'],
    OPENSSL_RAW_DATA, $iv, $tag
);
```

Если проверка целостности или дешифрование не проходят, выбрасывается исключение. При успехе возвращается исходное сообщение. База данных при этом не обновляется.

### 5. Проверка доступа и отображение

Контроллер `src/controllers/capsules.php` проверяет право просмотра через `find_visible_capsule()`. Владелец видит свою капсулу, а остальные пользователи — только открытые публичные капсулы. В `src/capsules.php` состояние определяется так:

```php
function capsule_is_opened(array $capsule): bool
{
    return $capsule['opened_at'] !== null;
}
```

В `views/show.php` закрытая капсула показывает замок и время ожидания. Только в ветке открытой капсулы выполняется:

```php
<div class="letter"><?= e(decrypt_message($capsule['message'])) ?></div>
```

В `views/partials/capsule-card.php` аналогично, только для открытой капсулы:

```php
<p class="excerpt"><?= e(excerpt(decrypt_message($capsule['message']))) ?></p>
```

Функция `e()` экранирует текст для HTML. KMS сам не знает дату открытия: это правило реализовано приложением и Lambda Opener.

### 6. Выпуск новой версии



Выпуск выполнен через AMI и Auto Scaling, как в ЛР7. При первом выпуске обнаружилась отдельная ошибка SNS: в конфигурации исходного сервера отсутствовала переменная `SNS_TOPIC_ARN`. Запись уже сохранялась в БД, но публикация события завершалась ошибкой. Это не было отказом KMS. Переменная была восстановлена, затем создан исправленный образ.

| Ресурс | Итоговая конфигурация |
|---|---|
| AMI | `timecapsule-dev-app-individual-kms-v2` |
| Launch Template | `timecapsule-dev-app-lt`, версия 5 (Default) |
| ASG | `timecapsule-dev-asg` |
| Instance Refresh | Successful, 100%, около 15 мин 55 сек |
| Серверы после выпуска | 2 экземпляра InService / Healthy |

<!-- Добавить проверенные и обезличенные скриншоты 05-kms-ami-created.png и 06-kms-instance-refresh.png -->

После обновления проверены главная страница, просмотр ранее открытой капсулы и создание новой капсулы `KMS Deployment Test`.

AWS теперь отвечает за защиту главного ключа и криптографические операции с ключами данных. Разработчик отвечает за IAM, формат данных, проверку доступа, обработку ошибок и контроль расходов.

## B3. Проверка результата и измерения

В выданном тексте задания описание B3 отсутствует, хотя отчёт требует таблицу B3. Поэтому здесь приведены фактически выполненные измерения выбранной метрики B1 и функциональные проверки. Время ответа до/после не измерялось.

### Шифрование

![Новая закрытая капсула](screenshots/07-after-kms-website.png)

Для сравнения выполнен запрос:

```sql
SELECT id, title, LEFT(message, 100) AS stored_message, opened_at
FROM capsules
WHERE title IN ('KMS Security Test Before', 'KMS Security Test After')
ORDER BY id;
```

![Сравнение записей до и после](screenshots/08-after-kms-database.png)

Запись ID 20 содержит обычный текст, ID 21 — строку `kms:v1:...`. Обе капсулы были закрыты. ID 21 была сохранена ещё при первом выпуске, несмотря на последующую ошибку SNS; это подтверждает шифрование до публикации события.

### Дешифрование

Создана капсула ID 23 `KMS Final Test` с сообщением `This message is protected by AWS KMS.` Для ускорения проверки дата открытия изменена на прошедшую:

```sql
UPDATE capsules
SET open_at = NOW() AT TIME ZONE 'UTC' - INTERVAL '1 minute'
WHERE id = 23;
```

Затем вручную вызвана Lambda `timecapsule-dev-opener` с событием `{}`. Она обработала четыре ожидавшие капсулы, включая ID 23. После обновления страницы исходный текст стал доступен.

![Дешифрованное сообщение на сайте](screenshots/09-kms-decryption-success.png)

```sql
SELECT id, title, LEFT(message, 60) AS stored_message, opened_at
FROM capsules WHERE id = 23;
```

![Сообщение остаётся зашифрованным после открытия](screenshots/10-kms-encrypted-after-opening.png)

| Проверка | До KMS | После KMS |
|---|---|---|
| Читаемый текст закрытой тестовой капсулы в БД | 1/1 (100%) | 0/1 (0%) |
| Текст закрытой капсулы на сайте | Скрыт | Скрыт |
| Текст открытой новой капсулы на сайте | — | Совпадает с исходным |
| Текст новой капсулы в БД после открытия | — | Зашифрован |
| Схема таблицы | TEXT | TEXT, без изменений |

Цель B1 достигнута на проверенных записях. Старые капсулы не были перешифрованы, поэтому нельзя утверждать, что вся БД теперь защищена.

## B4. Сбой сервиса

### Искусственный отказ

В политике `timecapsule-dev-app-kms` временно удалено действие `kms:GenerateDataKey`, оставлено `kms:Decrypt`. Попытка создать капсулу `KMS Failure Test` без вложения завершилась HTTP 500.

![Ошибка приложения](screenshots/11-kms-failure-test.png)




### Независимые функции

Главная страница, список капсул, выход и повторный вход продолжали работать. Просмотр `KMS Final Test` также работал, поскольку разрешение `kms:Decrypt` осталось.

![Просмотр ранее открытой капсулы во время сбоя](screenshots/12-kms-failure-independent-functions.png)

```sql
SELECT id, title, message FROM capsules
WHERE title = 'KMS Failure Test';
```

![Отсутствие записи после ошибки](screenshots/13-kms-failure-database.png)

Результат — 0 rows. Приложение не сохранило незашифрованное сообщение при ошибке. Это поведение fail closed: лучше отклонить операцию, чем нарушить конфиденциальность.

### Восстановление

Исходная версия IAM-политики с двумя разрешениями восстановлена. Создание `KMS Recovery Test` прошло успешно.

![Успешное создание после восстановления](screenshots/14-kms-recovery-success.png)

При полном отказе KMS перестанет работать и дешифрование новых открытых капсул; список с их предпросмотрами также может завершиться ошибкой. Такой полный отказ не проверялся. При наличии вложения оно сохраняется до шифрования, поэтому возможен оставшийся в S3 файл без записи БД; этот сценарий не тестировался.

Для раннего обнаружения отказа можно настроить отправку логов PHP-FPM в CloudWatch Logs, фильтр AccessDeniedException/KmsException и CloudWatch Alarm. Это рекомендация, а не реализованная настройка. Также желательно заменить общий HTTP 500 на понятное сообщение о временной недоступности операции.

## B5. Обоснование выбора

Полное сравнение трёх вариантов, расчёт расходов, плюсы и минусы: [ADR-0008](../adr/0008-message-encryption.md).

KMS выбран потому, что ключ управления отделён от базы данных и кода, а приложение получает только необходимые разрешения. Для небольшой нагрузки стоимость одного ключа составляет ориентировочно $1 в месяц плюс оплачиваемые запросы сверх бесплатного лимита. Расчёт является оценкой дополнительной стоимости, не фактическим счётом AWS.

## Завершение работы

После экспериментов ASG уменьшена до 0 экземпляров, RDS `lab5-db`, Bastion и исходный EC2 остановлены. EventBridge Scheduler и SQS-триггер Mailer отключены. Бюджет ZeroSpend был проверен; доступ к Bills отсутствовал, поэтому фактическая стоимость практики не подтверждена. ALB, KMS, EBS и снимки могут продолжать создавать расходы. RDS автоматически запускается после семи дней остановки. После защиты необходимо удалить ресурсы проекта и проверить Billing через день.



## Заключение

AWS KMS успешно интегрирован в TimeCapsule. Новые сообщения шифруются перед записью в PostgreSQL, а расшифровываются только при отображении открытой капсулы после проверки доступа. При отсутствии права GenerateDataKey приложение отклоняет создание капсулы, не сохраняя открытый текст. Решение защищает от чтения содержимого только через БД, но не от компрометации приложения с правом Decrypt; вложения, метаданные и старые сообщения не входят в объём этой защиты.

## Источники

- [AWS KMS — Developer Guide](https://docs.aws.amazon.com/kms/latest/developerguide/overview.html)
- [GenerateDataKey API](https://docs.aws.amazon.com/kms/latest/APIReference/API_GenerateDataKey.html)
- [Decrypt API](https://docs.aws.amazon.com/kms/latest/APIReference/API_Decrypt.html)
- [Encrypt API и ограничения](https://docs.aws.amazon.com/kms/latest/APIReference/API_Encrypt.html)
- [AWS KMS Pricing](https://aws.amazon.com/kms/pricing/)
- [AWS Pricing Calculator](https://calculator.aws/)
- [PHP OpenSSL](https://www.php.net/manual/en/function.openssl-encrypt.php)
