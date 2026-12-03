<?php
declare(strict_types=1);

final class RouterOsApi {
    private $socket = null;
    private int $timeout;

    public function __construct(string $host, int $port, int $timeout = 5) {
        $this->timeout = max(2, min(30, $timeout));
        $errno = 0; $errstr = '';
        $this->socket = @fsockopen($host, $port, $errno, $errstr, $this->timeout);
        if (!$this->socket) throw new RuntimeException("Tidak dapat terhubung ke RouterOS API: {$errstr} ({$errno})");
        stream_set_timeout($this->socket, $this->timeout);
    }

    private function writeLength(int $length): void {
        if ($length < 0x80) $data = chr($length);
        elseif ($length < 0x4000) { $length |= 0x8000; $data = chr(($length >> 8) & 0xff).chr($length & 0xff); }
        elseif ($length < 0x200000) { $length |= 0xC00000; $data = chr(($length >> 16) & 0xff).chr(($length >> 8) & 0xff).chr($length & 0xff); }
        elseif ($length < 0x10000000) { $length |= 0xE0000000; $data = chr(($length >> 24) & 0xff).chr(($length >> 16) & 0xff).chr(($length >> 8) & 0xff).chr($length & 0xff); }
        else $data = "\xF0".pack('N', $length);
        if (fwrite($this->socket, $data) === false) throw new RuntimeException('Gagal mengirim data API.');
    }

    private function readLength(): int {
        $c = fread($this->socket, 1);
        if ($c === '' || $c === false) throw new RuntimeException('Koneksi API terputus.');
        $b = ord($c);
        if (($b & 0x80) === 0) return $b;
        if (($b & 0xC0) === 0x80) return (($b & ~0xC0) << 8) | ord(fread($this->socket,1));
        if (($b & 0xE0) === 0xC0) return (($b & ~0xE0) << 16) | (ord(fread($this->socket,1)) << 8) | ord(fread($this->socket,1));
        if (($b & 0xF0) === 0xE0) return (($b & ~0xF0) << 24) | (ord(fread($this->socket,1)) << 16) | (ord(fread($this->socket,1)) << 8) | ord(fread($this->socket,1));
        if ($b === 0xF0) return unpack('N', fread($this->socket,4))[1];
        throw new RuntimeException('Panjang paket API tidak valid.');
    }

    private function readWord(): string {
        $length = $this->readLength();
        if ($length === 0) return '';
        $data = '';
        while (strlen($data) < $length && !feof($this->socket)) {
            $part = fread($this->socket, $length - strlen($data));
            if ($part === false || $part === '') break;
            $data .= $part;
        }
        if (strlen($data) !== $length) throw new RuntimeException('Paket API tidak lengkap.');
        return $data;
    }

    private function sendSentence(array $words): void {
        foreach ($words as $word) { $this->writeLength(strlen($word)); fwrite($this->socket, $word); }
        $this->writeLength(0);
    }

    private function readSentence(): array {
        $words = [];
        while (true) { $word = $this->readWord(); if ($word === '') break; $words[] = $word; }
        return $words;
    }

    public function command(string $command, array $arguments = []): array {
        $words = [$command];
        foreach ($arguments as $key => $value) $words[] = str_starts_with((string)$key, '?') ? (string)$key.'='.(string)$value : '='.$key.'='.(string)$value;
        $this->sendSentence($words);
        $rows = [];
        while (true) {
            $sentence = $this->readSentence();
            if (!$sentence) continue;
            $type = array_shift($sentence);
            $row = [];
            foreach ($sentence as $word) {
                if (str_starts_with($word, '=')) {
                    $pos = strpos($word, '=', 1);
                    if ($pos !== false) $row[substr($word,1,$pos-1)] = substr($word,$pos+1);
                }
            }
            if ($type === '!re') {
                $rows[] = $row;
            } elseif ($type === '!trap') {
                throw new RuntimeException($row['message'] ?? 'RouterOS API mengembalikan trap.');
            } elseif ($type === '!fatal') {
                throw new RuntimeException($row['message'] ?? 'RouterOS API fatal error.');
            } elseif ($type === '!empty') {
                break;
            } elseif ($type === '!done') {
                // Some RouterOS commands may return their single record in !done.
                // Preserve those attributes when no !re sentence was received.
                if (!$rows && $row) $rows[] = $row;
                break;
            }
        }
        return $rows;
    }

    public function login(string $username, string $password): void {
        $this->command('/login', ['name'=>$username, 'password'=>$password]);
    }

    public function close(): void { if (is_resource($this->socket)) fclose($this->socket); }
    public function __destruct() { $this->close(); }
}
