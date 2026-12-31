<?php

namespace App\Domain\Wireguard;

use Illuminate\Support\Str;

final class Peer implements KeyAwareInterface, VPNAddressInterface
{
    use KeyAwareTrait;
    use VPNAddressTrait;

    public function __construct(
        protected string $name,
        protected string $address,
        /** @var list<string> */
        protected array $allowedIps,
        protected string $publicKey,
        protected string $privateKey,
        protected string $preSharedKey = '',
    ) {
        $this->setKeys($publicKey, $privateKey, $preSharedKey);
    }

    public function getAllowedIpsParsed(): string
    {
        $result = [];
        foreach ($this->allowedIps as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            $result[] = $trimmed;
        }
        return join(', ', $result);
    }

    public function withAddress(string $address): self
    {
        $peer = clone $this;
        $peer->address = $address;

        return $peer;
    }

    /**
     * Cambia en sus redes permitidas la de la VPN, entera o en parte: con la
     * anterior, un peer que solo enruta esa red no llegaria al servidor.
     */
    public function withNetwork(string $previousNet, string $net): self
    {
        $previous = preg_quote(substr($previousNet, 0, -1), '#');
        $peer = clone $this;
        $peer->allowedIps = array_map(
            fn(string $range) => (string) preg_replace(
                "#^\\s*{$previous}(?=[0-9]+(/(2[4-9]|3[0-2]))?\\s*$)#",
                substr($net, 0, -1),
                $range,
            ),
            $this->allowedIps,
        );

        return $peer;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSlug(): string
    {
        return Str::slug($this->name);
    }

    /**
     * @return mixed[]
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'address' => $this->address,
            'publicKey' => $this->publicKey,
            'slug' => $this->getSlug(),
            'allowed_ips' => $this->allowedIps,
        ];
    }
}
