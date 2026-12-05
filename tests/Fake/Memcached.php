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

        public function getOption(int $option): mixed
        {
            return false;
        }

        /** @return list<array{host: string, port: int, type: string}> */
        public function getServerList(): array
        {
            return [];
        }
    }
}
