<?php
if (! class_exists(\Memcached::class)) {
    class Memcached
    {
        public const OPT_BINARY_PROTOCOL = 18;

        public function addServers(array $servers)
        {
        }

        public function setOption(int $option, mixed $value): bool
        {
            return true;
        }
    }
}