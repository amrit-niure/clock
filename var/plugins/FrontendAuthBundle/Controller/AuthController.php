<?php

namespace KimaiPlugin\FrontendAuthBundle\Controller;

use App\Entity\AccessToken;
use App\Entity\User;
use App\Repository\AccessTokenRepository;
use App\Repository\UserRepository;
use App\Security\UserChecker;
use KimaiPlugin\AuditTrailBundle\Service\AuditTrailRecorder;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

/**
 * Login and logout for the custom frontend.
 *
 * These routes live under /auth (not /api) because Kimai's access_control requires a signed-in user on every /api URL,
 * and a plugin cannot add rules to it. /auth is already public in Kimai's security config.
 */
final class AuthController
{
    private const TOKEN_NAME_PREFIX = 'Web app';

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly AccessTokenRepository $accessTokenRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly PasswordHasherFactoryInterface $passwordHasherFactory,
        private readonly UserChecker $userChecker,
        private readonly RateLimiterFactory $userLimiter,
        private readonly RateLimiterFactory $ipLimiter,
        private readonly int $tokenTtl,
        private readonly int $rememberTokenTtl,
        private readonly TotpAuthenticatorInterface $totp,
        private readonly AuditTrailRecorder $auditTrail,
    ) {
    }

    /**
     * Body: {"username": "...", "password": "...", "remember": false, "code": "123456"}. The username may also be the email address.
     * "code" is the current code from the authenticator app, for accounts with two-factor authentication: without it
     * they get 401 "two_factor_required" (after the password was checked), with a wrong one 401 "invalid_code".
     * Success (200): {"token": "...", "expiresAt": "2026-12-12T09:00:00+00:00", "user": {"id": 1, "username": "...", "displayName": "..."}}
     */
    #[Route(path: '/auth/frontend/login', name: 'frontend_auth_login', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        // Requiring JSON means a plain HTML form on another site cannot post here (no login CSRF).
        if ($request->getContentTypeFormat() !== 'json') {
            return $this->error(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, 'unsupported_media_type', 'Send the login as JSON.');
        }

        try {
            $body = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_request', 'The request body is not valid JSON.');
        }

        $username = \is_array($body) && \is_string($body['username'] ?? null) ? trim($body['username']) : '';
        $password = \is_array($body) && \is_string($body['password'] ?? null) ? $body['password'] : '';
        $remember = \is_array($body) && ($body['remember'] ?? false) === true;

        if ($username === '' || $password === '' || mb_strlen($username) > 180 || \strlen($password) > 4096) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'invalid_request', 'Enter your username and password.');
        }

        $ipLimit = $this->ipLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        $userLimit = $this->userLimiter->create(mb_strtolower($username))->consume();
        if (!$ipLimit->isAccepted() || !$userLimit->isAccepted()) {
            $retryAfter = max(
                $ipLimit->getRetryAfter()->getTimestamp(),
                $userLimit->getRetryAfter()->getTimestamp()
            ) - time();
            $response = $this->error(Response::HTTP_TOO_MANY_REQUESTS, 'too_many_attempts', 'Too many sign-in attempts. Try again in a few minutes.');
            $response->headers->set('Retry-After', (string) max(1, $retryAfter));
            $this->auditTrail->recordAuthentication('login_failed', $username, ['reason' => 'rate_limited']);

            return $response;
        }

        $user = $this->findInternalUser($username);

        if ($user === null) {
            // Hash anyway, so a wrong username takes as long as a wrong password and usernames cannot be guessed by timing.
            $this->passwordHasherFactory->getPasswordHasher(User::class)->hash($password);
            $this->auditTrail->recordAuthentication('login_failed', $username, ['reason' => 'invalid_credentials']);

            return $this->invalidCredentials();
        }

        if (!$this->passwordHasher->isPasswordValid($user, $password)) {
            $this->auditTrail->recordAuthentication('login_failed', $username, ['reason' => 'invalid_credentials']);
            return $this->invalidCredentials();
        }

        try {
            $this->userChecker->checkPreAuth($user);
            $this->userChecker->checkPostAuth($user);
        } catch (AccountStatusException) {
            $this->auditTrail->recordAuthentication('login_failed', $username, ['reason' => 'account_disabled']);
            return $this->error(Response::HTTP_FORBIDDEN, 'account_disabled', 'This account is disabled.');
        }

        // The second factor, checked only after the password, so it tells nothing to someone without the password.
        if ($user->isTotpAuthenticationEnabled()) {
            $code = \is_array($body) && \is_scalar($body['code'] ?? null) ? preg_replace('/\s+/', '', (string) $body['code']) : '';
            if ($code === '') {
                $this->auditTrail->recordAuthentication('login_challenge', $user->getUserIdentifier(), ['reason' => 'two_factor_required']);
                return $this->error(Response::HTTP_UNAUTHORIZED, 'two_factor_required', 'Enter the code from your authenticator app.');
            }
            if (!preg_match('/^\d{6}$/', $code) || !$this->totp->checkCode($user, $code)) {
                $this->auditTrail->recordAuthentication('login_failed', $user->getUserIdentifier(), ['reason' => 'invalid_two_factor_code']);
                return $this->error(Response::HTTP_UNAUTHORIZED, 'invalid_code', 'That code is not right. Enter the current code from your authenticator app.');
            }
        }

        // Same as Symfony's login: move old password hashes to the current algorithm.
        if ($this->passwordHasher->needsRehash($user)) {
            $this->userRepository->upgradePassword($user, $this->passwordHasher->hashPassword($user, $password));
        }

        $this->removeExpiredTokens($user);

        $expiresAt = new \DateTimeImmutable('+' . ($remember ? $this->rememberTokenTtl : $this->tokenTtl) . ' seconds');
        $accessToken = new AccessToken($user, bin2hex(random_bytes(32)));
        // Shown in the user's Kimai profile under API access, where it can also be revoked.
        $accessToken->setName(self::TOKEN_NAME_PREFIX . ' ' . date('Y-m-d H:i'));
        $accessToken->setExpiresAt($expiresAt);
        $this->accessTokenRepository->saveAccessToken($accessToken);
        $this->auditTrail->recordAuthentication('login', $user->getUserIdentifier(), ['remember' => $remember, 'method' => 'password']);

        $this->userLimiter->create(mb_strtolower($username))->reset();

        $response = new JsonResponse([
            'token' => $accessToken->getToken(),
            'expiresAt' => $expiresAt->format(\DATE_ATOM),
            'user' => [
                'id' => $user->getId(),
                'username' => $user->getUserIdentifier(),
                'displayName' => $user->getDisplayName(),
            ],
        ]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Deletes the token sent in "Authorization: Bearer <token>". Always answers 204, so it reveals nothing about tokens.
     */
    #[Route(path: '/auth/frontend/logout', name: 'frontend_auth_logout', methods: ['POST'])]
    public function logout(Request $request): Response
    {
        $header = $request->headers->get('Authorization', '');
        if (str_starts_with($header, 'Bearer ')) {
            $token = trim(substr($header, 7));
            if ($token !== '') {
                $accessToken = $this->accessTokenRepository->findByToken($token);
                if ($accessToken !== null) {
                    $user = $accessToken->getUser();
                    $this->accessTokenRepository->deleteAccessToken($accessToken);
                    $this->auditTrail->recordAuthentication('logout', $user->getUserIdentifier(), ['method' => 'token']);
                }
            }
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Only users with a Kimai password can sign in here (not LDAP or SAML users).
     */
    private function findInternalUser(string $username): ?User
    {
        try {
            $user = $this->userRepository->loadUserByIdentifier($username);
        } catch (UserNotFoundException) {
            return null;
        }

        if (!$user instanceof User || !$user->isInternalUser() || $user->getPassword() === null) {
            return null;
        }

        return $user;
    }

    private function removeExpiredTokens(User $user): void
    {
        foreach ($this->accessTokenRepository->findForUser($user) as $token) {
            if (!$token->isValid()) {
                $this->accessTokenRepository->deleteAccessToken($token);
            }
        }
    }

    private function invalidCredentials(): JsonResponse
    {
        return $this->error(Response::HTTP_UNAUTHORIZED, 'invalid_credentials', 'The username or password is incorrect.');
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return new JsonResponse(['error' => $code, 'message' => $message], $status);
    }
}
