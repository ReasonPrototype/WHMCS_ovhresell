<?php

// Minimal WHMCS stand-ins: a tblservers row and the DecryptPassword API.
namespace WHMCS\Database {
    class Capsule
    {
        /** @var list<array<string,mixed>> */
        public static array $servers = [];
        /** @var array<string,mixed> */
        private array $where = [];

        public static function schema(): never
        {
            throw new \RuntimeException('no database in tests');
        }

        public static function table(string $name): self
        {
            if ($name !== 'tblservers') {
                throw new \RuntimeException('unexpected table ' . $name);
            }
            return new self();
        }

        public function where(string $column, $value): self
        {
            $this->where[$column] = $value;
            return $this;
        }

        public function first(): ?object
        {
            foreach (self::$servers as $row) {
                if (array_intersect_assoc($this->where, $row) == $this->where) {
                    return (object) $row;
                }
            }
            return null;
        }
    }
}

namespace {
    require __DIR__ . '/assert.php';
    require __DIR__ . '/../lib/Helper.php';
    require __DIR__ . '/../lib/Database.php';

    use OvhVps\Helper;
    use WHMCS\Database\Capsule;

    const KEY = 'abcdefghijklmnopqrstuvwxyz012345';
    const CIPHER = 'Zm9v+YmFyYmF6cXV4Zm9vYmFyYmF6cXV4Zm9vYmFyYmF6cXV4Zm9vYmFyYmF6cXV4Zm9vYmFyYmF6cXV4==';

    function localAPI(string $command, array $values): array
    {
        // WHMCS decrypts its own ciphertext; anything else yields an empty value.
        return ['result' => 'success', 'password' => $values['password2'] === CIPHER ? KEY : ''];
    }

    check('plain key is used as is', Helper::readConsumerKey(KEY), KEY);
    check('surrounding whitespace is trimmed', Helper::readConsumerKey(" " . KEY . "\r\n"), KEY);
    check('encrypted key (WHMCS 9) is decrypted', Helper::readConsumerKey(CIPHER), KEY);
    check('undecryptable value is never sent to OVH', Helper::readConsumerKey('not/a+key=='), '');
    check('empty stays empty', Helper::readConsumerKey(''), '');

    $server = ['id' => 7, 'type' => 'ovhvps', 'username' => 'appkey', 'accesshash' => CIPHER];
    $params = ['serverid' => 7, 'serverusername' => 'appkey', 'serveraccesshash' => ''];

    Capsule::$servers = [$server];
    check('param wins over the saved server', Helper::consumerKey(['serveraccesshash' => str_repeat('b', 32)] + $params), str_repeat('b', 32));
    check('encrypted param is decrypted', Helper::consumerKey(['serveraccesshash' => CIPHER] + $params), KEY);
    check('empty param falls back to the saved server', Helper::consumerKey($params), KEY);
    check('fallback works without serverid', Helper::consumerKey(['serverusername' => 'appkey']), KEY);
    check('fallback never pairs a different app key', Helper::consumerKey(['serverid' => 7, 'serverusername' => 'other']), '');

    Capsule::$servers = [['accesshash' => KEY] + $server];
    check('legacy plaintext row still works', Helper::consumerKey($params), KEY);

    Capsule::$servers = [['type' => 'cpanel'] + $server];
    check('another module\'s server is never used', Helper::consumerKey($params), '');

    Capsule::$servers = [];
    $message = '';
    try {
        Helper::api(['serverusername' => 'appkey', 'serverpassword' => 'secret', 'serveraccesshash' => '']);
    } catch (\RuntimeException $e) {
        $message = $e->getMessage();
    }
    check('missing key is reported clearly', str_contains($message, 'Consumer Key') && str_contains($message, 'Access Hash'), true);

    done();
}
