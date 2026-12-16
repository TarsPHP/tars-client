<?php
// CLI regression for an idle push, fragmentation, coalesced replies and reconnect.
require_once __DIR__.'/../src/PushConnection.php';

function verifyPush($ok) {
    if (!$ok) throw new RuntimeException('Push regression failed');
}

function frame($id, $payload, $desc = '') {
    return TUPAPI::encodeRspPacket(1, 0, 0, $id, 0, $desc, [$payload], []);
}

$listener = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)explode(':', stream_socket_get_name($listener, false))[1];
$child = pcntl_fork();
verifyPush($child >= 0);
if (!$child) {
    for ($i = 1; $i <= 2; ++$i) {
        $peer = stream_socket_accept($listener, 4);
        verifyPush($peer && fread($peer, 1) === '?');
        $data = frame(0, 'before').frame($i, 'reply').frame(0, "idle\0".$i);
        fwrite($peer, substr($data, 0, 2));
        usleep(5000);
        fwrite($peer, substr($data, 2));
        if ($i === 1) fwrite($peer, frame(0, '', '_reconnect_'));
        fclose($peer);
    }
    exit(0);
}
fclose($listener);
$messages = [];
$client = new Tars\client\PushConnection(function ($data) use (&$messages) {
    $messages[] = $data;
});
for ($i = 1; $i <= 2; ++$i) {
    $reply = $client->invoke('127.0.0.1', $port, '?', $i, 3);
    verifyPush(TUPAPI::decode($reply, 1)['sBuffer'] === 'reply');
    verifyPush($client->poll(2000));
    if ($i === 1) {
        try {
            $client->poll(2000);
            throw new LogicException('Missing reconnect notice');
        } catch (RuntimeException $e) {
            verifyPush($e->getMessage() === 'Server requested reconnect');
        }
    }
}
verifyPush($messages === ['before', "idle\x001", 'before', "idle\x002"]);
pcntl_waitpid($child, $status);
verifyPush(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
echo "PHP_PUSH_OK\n";
