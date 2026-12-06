<?php
declare(strict_types=1);

/** Один ограниченный по времени SMTP-сеанс; не хранит транскрипт протокола. */
final class SmtpConnection
{
    /** @var resource|null Сокет текущего сеанса либо null после закрытия. */
    private mixed $stream = null;
    /** Завершающий маркер DATA попытались передать; потеря ACK теперь неоднозначна. */
    public bool $submitted = false;
    /** Получен окончательный SMTP 250; последующий сбой QUIT не отменяет успех. */
    public bool $accepted = false;
    private const TIMEOUT = 15;

    /**
     * Сохраняет проверенный конфиг без сетевого действия.
     * @param array<string,mixed> $settings Адрес, режим TLS и клиентский CA.
     * @return void Объект ещё не подключён.
     */
    public function __construct(#[SensitiveParameter] private readonly array $settings) {}

    /**
     * Открывает одиночный TCP/SMTPS-сокет и проверяет приветствие сервера.
     * @return void Соединение готово к EHLO; пароль ещё не передавался.
     * @throws MailDeliveryException При сети, сертификате или отказе приветствия.
     */
    public function connect(): void
    {
        $host = $this->settings['host'];
        $address = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $scheme = $this->settings['encryption'] === 'smtps' ? 'tls' : 'tcp';
        $context = stream_context_create(['ssl' => $this->tlsOptions()]);
        $this->stream = @stream_socket_client($scheme . '://' . $address . ':' . $this->settings['port'], $errno, $error, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($this->stream)) throw mail_delivery_failure('CONNECT', 0, false);
        stream_set_blocking($this->stream, true);
        $greeting = $this->response();
        if ($greeting['code'] !== 220) throw mail_delivery_failure('CONNECT', $greeting['code'], false);
    }

    /**
     * Создаёт локальные TLS-параметры с обязательной проверкой имени и цепочки.
     * @return array<string,mixed> Контекст TLS 1.2/1.3 без self-signed fallback.
     */
    private function tlsOptions(): array
    {
        $options = [
            'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false,
            'peer_name' => $this->settings['host'], 'SNI_enabled' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
        if (($this->settings['caFile'] ?? '') !== '') $options['cafile'] = mail_ca_file($this->settings['caFile']);
        return $options;
    }

    /**
     * После SMTP 220 переводит существующий сокет в проверенный TLS.
     * @return void Дальнейшие команды и AUTH идут только внутри TLS.
     * @throws MailDeliveryException При невозможности защитить соединение.
     */
    public function enableTls(): void
    {
        $this->setRemainingTimeout(microtime(true) + self::TIMEOUT);
        $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        if (@stream_socket_enable_crypto($this->stream, true, $method) !== true) throw mail_delivery_failure('STARTTLS', 0, false);
    }

    /**
     * Отправляет команду и сопоставляет только числовой код ответа.
     * @param string $label Безопасное имя этапа, без логина/пароля.
     * @param string $wire Команда без завершающего CRLF; секрет не журналируется.
     * @param list<int> $expected Разрешённые коды ответа.
     * @return array{code:int,lines:list<string>} Ограниченный ответ для разбора EHLO.
     * @throws MailDeliveryException При отказе или неверном ответе.
     */
    public function command(string $label, #[SensitiveParameter] string $wire, array $expected): array
    {
        $this->write($wire . "\r\n");
        $response = $this->response();
        if (!in_array($response['code'], $expected, true)) throw mail_delivery_failure($label, $response['code'], $this->submitted);
        return $response;
    }

    /**
     * Читает ограниченный многострочный ответ без сохранения в журнал.
     * @return array{code:int,lines:list<string>} Код и полезные строки EHLO.
     * @throws MailDeliveryException При тайм-ауте, EOF, длинной или сломанной строке.
     */
    private function response(): array
    {
        $lines = [];
        $code = null;
        $deadline = microtime(true) + self::TIMEOUT;
        for ($count = 0; $count < 100; $count++) {
            $this->setRemainingTimeout($deadline);
            $line = @fgets($this->stream, 1025);
            if (!is_string($line) || !str_ends_with($line, "\r\n") || !preg_match('/^(\d{3})(?:([- ])(.*))?\r\n$/D', $line, $match)) throw mail_delivery_failure('READ', 0, $this->submitted);
            $current = (int)$match[1];
            if ($code !== null && $code !== $current) throw mail_delivery_failure('READ', 0, $this->submitted);
            $code = $current;
            $lines[] = $match[3] ?? '';
            if (($match[2] ?? ' ') === ' ') return ['code' => $code, 'lines' => $lines];
        }
        throw mail_delivery_failure('READ', 0, $this->submitted);
    }

    /**
     * Записывает весь буфер с общим сроком, учитывая частичные записи сокета.
     * @param string $bytes Команда или MIME-данные, никогда не выводимые в ошибку.
     * @return void Все байты переданы локальному сокету.
     * @throws MailDeliveryException При тайм-ауте или разрыве.
     */
    private function write(#[SensitiveParameter] string $bytes): void
    {
        $offset = 0;
        $deadline = microtime(true) + self::TIMEOUT;
        while ($offset < strlen($bytes)) {
            $this->setRemainingTimeout($deadline);
            $written = @fwrite($this->stream, substr($bytes, $offset));
            if ($written === false || $written === 0) throw mail_delivery_failure('WRITE', 0, $this->submitted);
            $offset += $written;
        }
    }

    /**
     * Не позволяет тайм-ауту обновляться бесконечно на каждой строке/записи.
     * @param float $deadline Абсолютный срок microtime(true).
     * @return void Остаток срока установлен для следующего чтения/записи.
     * @throws MailDeliveryException При исчерпании общего срока этапа.
     */
    private function setRemainingTimeout(float $deadline): void
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0 || !is_resource($this->stream)) throw mail_delivery_failure('TIMEOUT', 0, $this->submitted);
        $seconds = (int)$remaining;
        stream_set_timeout($this->stream, $seconds, max(1, (int)(($remaining - $seconds) * 1_000_000)));
    }

    /**
     * Завершает DATA с dot-stuffing и отличает принятие от потерянного ACK.
     * @param string $mime MIME-письмо с CRLF, без SMTP-маркера окончания.
     * @return void Получен окончательный SMTP 250.
     * @throws MailDeliveryException Неизвестный исход после DATA запрещает автоповтор.
     */
    public function submit(#[SensitiveParameter] string $mime): void
    {
        $stuffed = preg_replace('/^\./m', '..', $mime);
        $this->write(rtrim($stuffed, "\r\n") . "\r\n");
        // После попытки отправить терминатор результат без ACK уже неоднозначен.
        $this->submitted = true;
        $this->write(".\r\n");
        $response = $this->response();
        if ($response['code'] !== 250) throw mail_delivery_failure('DATA END', $response['code'], true);
        $this->accepted = true;
    }

    /**
     * Закрывает сокет; сбой QUIT после SMTP 250 не отменяет доказанное принятие.
     * @return void Ресурс освобождён без исключений и журналирования.
     */
    public function close(): void
    {
        if (!is_resource($this->stream)) return;
        @fwrite($this->stream, "QUIT\r\n");
        @fclose($this->stream);
        $this->stream = null;
    }
}
