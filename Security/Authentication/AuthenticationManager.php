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

namespace BackBee\Security\Authentication;

use BackBee\Security\Exception\SecurityException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationManagerInterface;
use Symfony\Component\Security\Core\Authentication\Provider\AuthenticationProviderInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\AuthenticationEvents;
use Symfony\Component\Security\Core\Event\AuthenticationEvent;
use Symfony\Component\Security\Core\Event\AuthenticationFailureEvent;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\ProviderNotFoundException;
use Symfony\Component\Security\Core\Exception\UsernameNotFoundException;
use function get_class;

/**
 * Authentication manager.
 *
 * @category  BackBee
 *
 * @copyright Lp digital system
 *
 * @author    c.rouillon <charles.rouillon@lp-digital.fr>
 * @author    Djoudi Bensid <djoudi.bensid@lp-digital.fr>
 */
class AuthenticationManager implements AuthenticationManagerInterface
{
    /**
     * @var array
     */
    private $_providers;

    /**
     * @var bool
     */
    private $_eraseCredentials;

    /**
     * @var EventDispatcherInterface
     */
    private $_eventDispatcher;

    /**
     * Constructor.
     *
     * @param array $providers        An array of AuthenticationProviderInterface instances
     * @param null  $dispatcher
     * @param bool  $eraseCredentials Whether to erase credentials after authentication or not
     */
    public function __construct(array $providers, $dispatcher = null, bool $eraseCredentials = true)
    {
        $this->addProviders($providers);

        if (null !== $dispatcher) {
            $this->setEventDispatcher($dispatcher);
        }

        $this->_eraseCredentials = $eraseCredentials;
    }

    /**
     * Set event dispatcher.
     *
     * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $dispatcher
     *
     * @return $this
     */
    public function setEventDispatcher(EventDispatcherInterface $dispatcher): AuthenticationManager
    {
        $this->_eventDispatcher = $dispatcher;

        return $this;
    }

    /**
     * Add provider.
     *
     * @param \Symfony\Component\Security\Core\Authentication\Provider\AuthenticationProviderInterface $provider
     *
     * @return $this
     */
    public function addProvider(AuthenticationProviderInterface $provider): AuthenticationManager
    {
        $this->_providers[] = $provider;

        return $this;
    }

    /**
     * Add providers.
     *
     * @param array $providers
     *
     * @return $this
     */
    public function addProviders(array $providers): AuthenticationManager
    {
        foreach ($providers as $provider) {
            $this->addProvider($provider);
        }

        return $this;
    }

    /**
     * Authenticate.
     *
     * @param \Symfony\Component\Security\Core\Authentication\Token\TokenInterface $token
     *
     * @return \Symfony\Component\Security\Core\Authentication\Token\TokenInterface
     * @throws \BackBee\Security\Exception\SecurityException
     */
    public function authenticate(TokenInterface $token): TokenInterface
    {
        $lastException = null;
        $result = null;

        foreach ($this->_providers as $provider) {
            if (!$provider->supports($token)) {
                continue;
            }

            try {
                $result = $provider->authenticate($token);

                if (null !== $result) {
                    break;
                }
            } catch (AccountStatusException | BadCredentialsException | UsernameNotFoundException $e) {
                throw $e;
            } catch (AuthenticationException | SecurityException $e) {
                $lastException = $e;
            }
        }

        if (null !== $result) {
            if (true === $this->_eraseCredentials) {
                $result->eraseCredentials();
            }

            if (null !== $this->_eventDispatcher) {
                $this->_eventDispatcher->dispatch(
                    AuthenticationEvents::AUTHENTICATION_SUCCESS,
                    new AuthenticationEvent($result)
                );
            }

            return $result;
        }

        if (null === $lastException) {
            $lastException = new ProviderNotFoundException(
                sprintf('No Authentication Provider found for token of class "%s".', get_class($token))
            );
        }

        if (null !== $this->_eventDispatcher) {
            $exception = $lastException;
            if ($exception instanceof SecurityException) {
                $exception = new AuthenticationException($exception->getMessage(), $exception->getCode(), $exception);
            }

            $this->_eventDispatcher->dispatch(
                AuthenticationEvents::AUTHENTICATION_FAILURE,
                new AuthenticationFailureEvent($token, $exception)
            );
        }

        throw $lastException;
    }
}
