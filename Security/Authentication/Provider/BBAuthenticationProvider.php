<?php

/*
 * Copyright (c) 2011-2021 Lp Digital
 *
 * This file is part of BackBee Standalone.
 *
 * BackBee is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with BackBee Standalone. If not, see <https://www.gnu.org/licenses/>.
 */

namespace BackBee\Security\Authentication\Provider;

use BackBee\Bundle\Registry;
use BackBee\Security\Encoder\RequestSignatureEncoder;
use BackBee\Security\Exception\SecurityException;
use BackBee\Security\Token\BBUserToken;
use DateTime;
use Exception;
use RuntimeException;
use Symfony\Component\Security\Core\Authentication\Provider\AuthenticationProviderInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Encoder\EncoderFactoryInterface;
use Symfony\Component\Security\Core\Encoder\MessageDigestPasswordEncoder;
use Symfony\Component\Security\Core\Encoder\PlaintextPasswordEncoder;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CredentialsExpiredException;
use Symfony\Component\Security\Core\Exception\UsernameNotFoundException;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use function get_class;

/**
 * Retrieves BBUser for BBUserToken.
 *
 * @category    BackBee
 *
 * @copyright   Lp digital system
 * @author      c.rouillon <charles.rouillon@lp-digital.fr>
 */
class BBAuthenticationProvider implements AuthenticationProviderInterface
{
    /**
     * The nonce directory.
     *
     * @var string
     */
    private $nonceDir;

    /**
     * The user provider use to retrieve user.
     *
     * @var \Symfony\Component\Security\Core\User\UserProviderInterface
     */
    protected $userProvider;

    /**
     * The lifetime of the connection.
     *
     * @var int
     */
    protected $lifetime;

    /**
     * The DB Registry repository to used to store nonce rather than file.
     *
     * @var \BackBee\Bundle\Registry\Repository
     */
    private $registryRepository;

    /**
     * The encoders factory.
     *
     * @var \Symfony\Component\Security\Core\Encoder\EncoderFactoryInterface
     */
    protected $encoderFactory;

    /**
     * Class constructor.
     *
     * @param \Symfony\Component\Security\Core\User\UserProviderInterface           $userProvider
     * @param string                                                                $nonceDir
     * @param int                                                                   $lifetime
     * @param null                                                                  $registryRepository
     * @param null|\Symfony\Component\Security\Core\Encoder\EncoderFactoryInterface $encoderFactory
     */
    public function __construct(
        UserProviderInterface $userProvider,
        string $nonceDir,
        int $lifetime = 300,
        $registryRepository = null,
        EncoderFactoryInterface $encoderFactory = null
    ) {
        $this->userProvider = $userProvider;
        $this->nonceDir = $nonceDir;
        $this->lifetime = $lifetime;
        $this->registryRepository = $registryRepository;
        $this->encoderFactory = $encoderFactory;

        if (null === $this->registryRepository && false === file_exists($this->nonceDir) && !mkdir(
            $concurrentDirectory = $this->nonceDir,
            0700,
            true
        ) && !is_dir($concurrentDirectory)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $concurrentDirectory));
        }
    }

    /**
     * Attempts to authenticate a TokenInterface object.
     *
     * @param \Symfony\Component\Security\Core\Authentication\Token\TokenInterface $token
     *
     * @return \BackBee\Security\Token\BBUserToken
     *
     * @throws \BackBee\Security\Exception\SecurityException
     * @throws \Exception
     */
    public function authenticate(TokenInterface $token): BBUserToken
    {
        if (false === $this->supports($token)) {
            throw new SecurityException('Invalid token provided', SecurityException::UNSUPPORTED_TOKEN);
        }

        try {
            $user = $this->userProvider->loadUserByUsername($token->getUsername());
        } catch (UsernameNotFoundException $exception) {
            throw new UsernameNotFoundException($exception->getMessage(), SecurityException::UNKNOWN_USER);
        }

        try {
            $secret = $user->getPassword();
            if ($this->encoderFactory) {
                try {
                    $encoder = $this->encoderFactory->getEncoder($user);

                    if ($encoder instanceof PlaintextPasswordEncoder) {
                        $secret = md5($secret);
                    } elseif ($encoder instanceof MessageDigestPasswordEncoder) {
                        // $secret is already md5 encoded
                        // NB: only md5 algo without salt is currently supported due to frontend dependency
                    } else {
                        // currently, there is a dependency on md5 in frontend so all other encoders can't be supported
                        throw new RuntimeException('Encoder is not supported: ' . get_class($encoder));
                    }
                } catch (RuntimeException $e) {
                    // no encoder defined
                    $secret = md5($secret);
                }
            } else {
                // no encoder - still have to encode with md5
                $secret = md5($secret);
            }

            $this->checkNonce($token, $secret);
        } catch (Exception $e) {
            $this->clearNonce($token);
            throw $e;
        }

        $validToken = new BBUserToken($user->getRoles());
        $validToken
            ->setUser($user)
            ->setNonce($token->getNonce())
            ->setCreated(new DateTime())
            ->setLifetime($this->lifetime);

        $this->writeNonceValue($validToken);

        return $validToken;
    }

    /**
     * Checks whether this provider supports the given token.
     *
     * @codeCoverageIgnore
     *
     * @param \Symfony\Component\Security\Core\Authentication\Token\TokenInterface $token
     *
     * @return boolean
     */
    public function supports(TokenInterface $token): bool
    {
        return $token instanceof BBUserToken;
    }

    /**
     * Clear nonce file for the current token.
     *
     * @param \Symfony\Component\Security\Core\Authentication\Token\TokenInterface $token
     */
    public function clearNonce(TokenInterface $token): void
    {
        if (true === $this->supports($token) && null !== $token->getNonce()) {
            $this->removeNonce($token->getNonce());
        }
    }

    /**
     * Checks for a valid nonce file according to the WSE.
     *
     * @param \BackBee\Security\Token\BBUserToken $token
     * @param string                              $secret The secret (ie password) to be checked
     *
     * @return boolean
     *
     * @throws \BackBee\Security\Exception\SecurityException
     */
    protected function checkNonce(BBUserToken $token, string $secret): bool
    {
        $digest = $token->getDigest();
        $nonce = $token->getNonce();
        $created = $token->getCreated();

        if (time() - strtotime($created) > 300) {
            throw new SecurityException('Request expired', SecurityException::EXPIRED_TOKEN);
        }

        if (md5($nonce . $created . $secret) !== $digest) {
            throw new BadCredentialsException(
                'Invalid credentials.',
                SecurityException::INVALID_CREDENTIALS
            );
        }

        $value = $this->readNonceValue($nonce);

        if (null !== $value && $value[0] + $this->lifetime < time()) {
            throw new CredentialsExpiredException(
                'Credentials have expired.',
                SecurityException::EXPIRED_AUTH
            );
        }

        return true;
    }

    /**
     * Returns the nonce value if found, NULL otherwise.
     *
     * @param string $nonce
     *
     * @return null|array
     */
    protected function readNonceValue(string $nonce): ?array
    {
        $value = null;

        if (null === $this->registryRepository) {
            if (true === is_readable($this->nonceDir . DIRECTORY_SEPARATOR . $nonce)) {
                $value = file_get_contents($this->nonceDir . DIRECTORY_SEPARATOR . $nonce);
            }
        } else {
            $value = $this->getRegistry($nonce)->getValue();
        }

        if (null !== $value) {
            $value = explode(';', $value);
        }

        return $value;
    }

    /**
     * Updates the nonce value.
     *
     * @param \BackBee\Security\Token\BBUserToken $token
     */
    protected function writeNonceValue(BBUserToken $token): void
    {
        $now = strtotime($token->getCreated());
        $nonce = $token->getNonce();
        $signature_generator = new RequestSignatureEncoder();
        $signature = $signature_generator->createSignature($token);
        if (null === $this->registryRepository) {
            file_put_contents($this->nonceDir . DIRECTORY_SEPARATOR . $nonce, "$now;$signature");
        } else {
            $registry = $this->getRegistry($nonce)->setValue("$now;$signature");
            $this->registryRepository->save($registry);
        }
    }

    /**
     * Removes the nonce.
     *
     * @param string $nonce
     */
    protected function removeNonce(string $nonce): void
    {
        if (null === $this->registryRepository) {
            @unlink($this->nonceDir . DIRECTORY_SEPARATOR . $nonce);
        } else {
            $registry = $this->getRegistry($nonce);
            $this->registryRepository->remove($registry);
        }
    }

    /**
     * Returns a Registry entry for $nonce.
     *
     * @param string $nonce
     *
     * @return \BackBee\Bundle\Registry
     */
    private function getRegistry(string $nonce): Registry
    {
        if (null === $registry = $this->registryRepository->findOneBy(['key' => $nonce, 'scope' => 'SECURITY.NONCE'])) {
            $registry = new Registry();
            $registry->setKey($nonce)->setScope('SECURITY.NONCE');
        }

        return $registry;
    }
}
