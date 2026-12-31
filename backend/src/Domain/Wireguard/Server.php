<?php

namespace App\Domain\Wireguard;

use Illuminate\Support\Str;

final class Server implements KeyAwareInterface, VPNAddressInterface
{
    use KeyAwareTrait;
    use VPNAddressTrait;

    public function __construct(
        protected string $address,
        protected string $ip,
        protected int $listenPort = 51820,
        protected string $dns = '',
        /** @var list<string> */
        protected array $postUp = [],
        /** @var list<string> */
        protected array $postDown = [],
        protected string $interface = '',
    ) {
        $this->setKeys('', '');
    }

    public function getPostDownParsed(): string
    {
        $result = [];
        foreach ($this->postDown as $line) {
            if (Str::startsWith($line, '#')) {
                continue;
            }
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            $result[] = strtr($trimmed, [
                '%interface%' => $this->getInterface(),
                '%address%' => $this->getAddress(),
                '%net%' => $this->getNet(),
            ]);
        }
        return join('; ', $result);
    }

    public function getNet(): string
    {
        $parts = explode('.', $this->getAddress());
        $parts[3] = '0';
        return implode('.', $parts);
    }

    /** La IP de la red /24 del servidor que termina en ese número. */
    public function hostAddress(int $number): string
    {
        return (string) preg_replace('/[0-9]+$/', (string) $number, $this->address);
    }

    /** Si un peer puede usarla: de .2 a .254 en la red del servidor y distinta de la suya. */
    public function acceptsPeerAddress(string $address): bool
    {
        if (
            $address === $this->address
            || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
        ) {
            return false;
        }
        $number = (int) substr((string) strrchr($address, '.'), 1);

        return $number >= 2 && $number <= 254 && $this->hostAddress($number) === $address;
    }

    public function getPostUpParsed(): string
    {
        $result = [];
        foreach ($this->postUp as $line) {
            if (Str::startsWith($line, '#')) {
                continue;
            }
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            $result[] = strtr($trimmed, [
                '%interface%' => $this->getInterface(),
                '%address%' => $this->getAddress(),
                '%net%' => $this->getNet(),
            ]);
        }
        return join('; ', $result);
    }

    public function getInterface(): string
    {
        return $this->interface;
    }

    public function getIp(): string
    {
        return $this->ip;
    }

    public function getListenPort(): int
    {
        return $this->listenPort;
    }

    public function getDns(): string
    {
        return $this->dns;
    }

    /**
     * @return mixed[]
     */
    public function toArray(): array
    {
        return [
            'address' => $this->address,
            'ip' => $this->ip,
            'port' => $this->listenPort,
            'dns' => $this->dns,
            'public_key' => $this->publicKey,
            'post_up' => $this->postUp,
            'post_down' => $this->postDown,
            'interface' => $this->interface,
        ];
    }
}
