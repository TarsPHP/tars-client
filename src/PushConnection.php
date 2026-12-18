<?php
namespace Tars\client;

/** One reader per connection. Never replay a request after a failed write. */
final class PushConnection
{
    private $stream;
    private $endpoint;
    private $callback;
    private $busy = false;

    public function __construct(callable $callback)
    {
        $this->callback = $callback;
    }

    private function close()
    {
        if (is_resource($this->stream)) fclose($this->stream);
        $this->stream = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    public function invoke($host, $port, $request, $id, $timeout)
    {
        if ($this->busy) throw new \LogicException('Reentrant push connection');
        $this->busy = true;
        try {
            $deadline = microtime(true) + $timeout;
            $endpoint = "tcp://$host:$port";
            if ($endpoint !== $this->endpoint || !$this->stream || feof($this->stream)) {
                $this->close();
                $this->stream = stream_socket_client($endpoint, $errno, $message, $timeout);
                if (!$this->stream) throw new \RuntimeException($message, $errno);
                $this->endpoint = $endpoint;
            }
            for ($offset = 0; $offset < strlen($request); $offset += $n) {
                $this->setDeadline($deadline);
                $n = fwrite($this->stream, substr($request, $offset));
                if (!$n) throw new \RuntimeException('Push socket write failed');
            }
            do {
                $reply = $this->receive($deadline, $id);
            } while ($reply === null);
            return $reply;
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        } finally {
            $this->busy = false;
        }
    }

    public function poll($timeoutMs)
    {
        if ($this->busy) throw new \LogicException('Reentrant push connection');
        if ($timeoutMs <= 0) throw new \InvalidArgumentException('pollPush requires a positive timeout');
        if (!$this->stream) return false;
        $this->busy = true;
        try {
            $deadline = microtime(true) + $timeoutMs / 1000;
            $read = [$this->stream];
            $write = $except = null;
            $ready = stream_select($read, $write, $except, (int)($timeoutMs / 1000), ($timeoutMs % 1000) * 1000);
            if ($ready === false) throw new \RuntimeException('Push select failed');
            if (!$ready) return false;
            $this->receive($deadline, null);
            return true;
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        } finally {
            $this->busy = false;
        }
    }

    private function setDeadline($deadline)
    {
        $us = (int)(($deadline - microtime(true)) * 1000000);
        if ($us <= 0) throw new \RuntimeException('Push socket timeout');
        stream_set_timeout($this->stream, (int)($us / 1000000), $us % 1000000);
    }

    private function readExact($size, $deadline)
    {
        $data = '';
        while (strlen($data) < $size) {
            $this->setDeadline($deadline);
            $chunk = fread($this->stream, $size - strlen($data));
            if ($chunk === false || $chunk === '') throw new \RuntimeException('Push connection closed or timed out');
            $data .= $chunk;
        }
        return $data;
    }

    private function receive($deadline, $expected)
    {
        $header = $this->readExact(4, $deadline);
        $size = unpack('N', $header)[1];
        if ($size <= 4 || $size > 32 * 1024 * 1024) throw new \RuntimeException('Invalid push frame size');
        $frame = $header.$this->readExact($size - 4, $deadline);
        $packet = \TUPAPI::decode($frame, 1);
        // Some versions of phptars omit the ID for RPC exceptions.
        if ($packet['iRet'] != 0 && $expected !== null) return $frame;
        if (($packet['iVersion'] ?? null) !== 1 || ($packet['cPacketType'] ?? null) !== 0) {
            throw new \RuntimeException('Unexpected push packet header');
        }
        if (!isset($packet['iRequestId'])) throw new \RuntimeException('Invalid response');
        if ($packet['iRequestId'] === 0) {
            if (($packet['sResultDesc'] ?? '') === '_reconnect_') throw new \RuntimeException('Server requested reconnect');
            try {
                call_user_func($this->callback, $packet['sBuffer']);
            } catch (\Throwable $failure) {
                // A subscriber exception must not discard the outstanding RPC reply.
                error_log('TARS push callback failed: '.get_class($failure));
            }
            return null;
        }
        if ($packet['iRequestId'] !== $expected) throw new \RuntimeException('Unexpected response ID');
        return $frame;
    }
}
