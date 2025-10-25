<?php
class Security {
    private static $salt = 'XyZ@2025!abc123';
    private static $rounds = 3;

    public static function custom_hash($password) {
        $result = $password;
        for ($r = 0; $r < self::$rounds; $r++) {
            $temp = '';
            for ($i = 0; $i < strlen($result); $i++) {
                $char = ord($result[$i]);
                $saltChar = ord(self::$salt[$i % strlen(self::$salt)]);
                $mix = ($char ^ $saltChar) + ($char << 1);
                $hex = dechex($mix);
                $temp .= $hex;
            }
            $base64 = base64_encode($temp);
            $result = substr($temp, 0, 16) . substr($base64, -16);
        }
        return strtoupper($result);
    }
}
?>