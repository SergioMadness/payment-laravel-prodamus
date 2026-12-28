<?php namespace professionalweb\payment\drivers\prodamus;

class Hmac
{
    public static function create($data, $key, $algo = 'sha256')
    {
        if (!is_string($key) || trim($key) === '' || !in_array($algo, hash_hmac_algos(), true)) {
            return false;
        }

        $data = (array)$data;
        array_walk_recursive($data, static function (&$value) {
            $value = (string)$value;
        });
        self::sortKeys($data);
        // Prodamus signs UTF-8 JSON with escaped slashes, including those in the return URLs.
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);

        return $json === false ? false : hash_hmac($algo, $json, $key);
    }

    public static function verify($data, $key, $sign, $algo = 'sha256'): bool
    {
        $expected = self::create($data, $key, $algo);

        return is_string($expected) && is_string($sign) && hash_equals($expected, strtolower($sign));
    }

    private static function sortKeys(array &$data): void
    {
        ksort($data, SORT_REGULAR);
        foreach ($data as &$value) {
            if (is_array($value)) {
                self::sortKeys($value);
            }
        }
    }
}
