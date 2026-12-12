<?php

namespace KimaiPlugin\FrontendAuthBundle\Controller;

use App\Entity\Team;
use App\Entity\User;
use App\Form\Type\SkinType;
use App\Form\Model\TotpActivation;
use App\Model\Statistic\StatisticDate;
use App\Repository\Query\TimesheetStatisticQuery;
use App\Repository\TimesheetRepository;
use App\Repository\UserRepository;
use App\Timesheet\DateTimeFactory;
use App\Timesheet\TimesheetStatisticService;
use App\User\UserService;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelHigh;
use Endroid\QrCode\RoundBlockSizeMode\RoundBlockSizeModeMargin;
use Endroid\QrCode\Writer\PngWriter;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Kimai's own profile screens that its API leaves out: the profile overview (statistics per month), changing your own
 * password (with the current one, as Kimai asks), and two-factor authentication. Same permissions as Kimai's pages.
 */
final class ProfileController
{
    public function __construct(
        private readonly Security $security,
        private readonly UserRepository $users,
        private readonly UserService $userService,
        private readonly TimesheetRepository $timesheets,
        private readonly TimesheetStatisticService $statistics,
        private readonly TotpAuthenticatorInterface $totp,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * The custom frontend's equivalent of Kimai's first-login wizard.
     * The wizard state is kept in Kimai's internal __wizards__ preference so
     * it follows the user across browsers and matches the classic frontend.
     */
    #[Route(path: '/api/frontend/wizard', name: 'frontend_wizard', methods: ['GET'])]
    public function wizard(): JsonResponse
    {
        $me = $this->security->getUser();
        if (!$me instanceof User) {
            return $this->error(Response::HTTP_UNAUTHORIZED, 'Not signed in.');
        }

        return new JsonResponse([
            'needsSetup' => !$me->hasSeenWizard('profile'),
            'introComplete' => $me->hasSeenWizard('intro'),
            'profileComplete' => $me->hasSeenWizard('profile'),
            'values' => [
                'timezone' => $me->getTimezone(),
                'skin' => $me->getSkin(),
            ],
            'options' => [
                'timezones' => \DateTimeZone::listIdentifiers(),
                'skins' => [
                    ['value' => 'auto', 'label' => 'Automatic'],
                    ['value' => 'default', 'label' => 'Light'],
                    ['value' => 'dark', 'label' => 'Dark'],
                ],
            ],
        ]);
    }

    /** Saves the profile step and completes the first-login wizard. */
    #[Route(path: '/api/frontend/wizard/profile', name: 'frontend_wizard_profile', methods: ['PATCH'])]
    public function saveWizardProfile(Request $request): Response
    {
        $me = $this->security->getUser();
        if (!$me instanceof User) {
            return $this->error(Response::HTTP_UNAUTHORIZED, 'Not signed in.');
        }

        $body = $this->body($request);
        $timezone = $body['timezone'] ?? null;
        $skin = $body['skin'] ?? null;

        if (!\is_string($timezone) || !\in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Choose a supported timezone.');
        }
        $skins = array_values(SkinType::CHOICES);
        if (!\is_string($skin) || !\in_array($skin, $skins, true)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Choose a supported theme.');
        }

        // Job4Online uses English consistently; keep these Kimai preferences
        // explicit even when the first-login form does not expose them.
        $me->setLanguage('en');
        $me->setLocale('en');
        $me->setTimezone($timezone);
        $me->setPreferenceValue('skin', $skin);
        // The SPA presents the intro and profile steps as one guided flow.
        $me->setWizardAsSeen('intro');
        $me->setWizardAsSeen('profile');
        $this->userService->saveUser($me);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** The profile overview, like Kimai's /profile/{username}. Query: user (default yourself). */
    #[Route(path: '/api/frontend/profile', name: 'frontend_profile', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        $me = $this->security->getUser();
        if (!$me instanceof User) {
            return $this->error(Response::HTTP_UNAUTHORIZED, 'Not signed in.');
        }
        $profile = $request->query->has('user') ? $this->users->find($request->query->getInt('user')) : $me;
        if (!$profile instanceof User || !$this->security->isGranted('view', $profile)) {
            return $this->error(Response::HTTP_NOT_FOUND, 'No such user.');
        }

        $factory = DateTimeFactory::createByUser($profile);
        $stats = $this->timesheets->getUserStatistics($profile);
        $since = $profile->getWorkStartingDay() ?? $this->statistics->findFirstRecordDate($profile);
        // like Kimai: whole years, from the first entry to the end of this month
        $begin = $factory->createStartOfYear($since ?? $factory->getStartOfMonth());
        $months = $this->statistics->getMonthlyStats(new TimesheetStatisticQuery($begin, $factory->getEndOfMonth(), [$profile]))[0];

        $years = [];
        foreach (array_reverse($months->getYears()) as $year) {
            $list = array_values(array_map(fn (StatisticDate $m) => [
                'month' => (int) $m->getDate()->format('n'),
                'duration' => $m->getDuration(),
                'billable' => $m->getBillableDuration(),
            ], $months->getYear((string) $year) ?? []));
            $years[] = ['year' => (int) $year, 'duration' => array_sum(array_column($list, 'duration')), 'months' => $list];
        }

        $showTeams = $this->security->isGranted('teams', $profile) || $this->security->isGranted('view_team_member', $profile);

        return new JsonResponse([
            'user' => [
                'id' => $profile->getId(),
                'username' => $profile->getUserIdentifier(),
                'name' => $profile->getDisplayName(),
                'title' => $profile->getTitle(),
                'email' => $profile->getEmail(),
                'accountNumber' => $profile->getAccountNumber(),
                'initials' => $profile->getInitials(),
                'color' => $profile->getColor(),
                'registeredAt' => $profile->getRegisteredAt()?->format('Y-m-d'),
                'enabled' => $profile->isEnabled(),
            ],
            'firstEntry' => $since?->format('Y-m-d'),
            'durationTotal' => $stats->getDurationTotal(),
            'durationMonth' => $stats->getDurationThisMonth(),
            'years' => $years,
            'teams' => $showTeams ? array_map(fn (Team $t) => ['id' => $t->getId(), 'name' => $t->getName(), 'lead' => $profile->isTeamleadOf($t)], $profile->getTeams()) : [],
            'twoFactor' => $profile->isTotpAuthenticationEnabled(),
            'can' => [
                'edit' => $this->security->isGranted('edit', $profile),
                'password' => $this->security->isGranted('password', $profile),
                'twoFactor' => $this->security->isGranted('2fa', $profile),
                'apiToken' => $this->security->isGranted('api-token', $profile),
                'preferences' => $this->security->isGranted('preferences', $profile),
                'hourlyRate' => $this->security->isGranted('hourly-rate', $profile),
                'report' => $profile->getId() === $me->getId() ? $this->security->isGranted('report:user') : $this->security->isGranted('report:other'),
            ],
        ]);
    }

    /** Changes your own password. Body: {"current": "...", "password": "..."}. Kimai's password rules apply, and the new one must differ. */
    #[Route(path: '/api/frontend/profile/password', name: 'frontend_profile_password', methods: ['PATCH'])]
    public function password(Request $request): Response
    {
        $me = $this->security->getUser();
        if (!$me instanceof User || !$this->security->isGranted('password', $me)) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not change your password.');
        }
        $body = $this->body($request);
        $current = $body['current'] ?? null;
        $password = $body['password'] ?? null;
        if (!\is_string($current) || $current === '' || !$this->passwordHasher->isPasswordValid($me, $current)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Your current password is not right.');
        }
        if (!\is_string($password) || $password === '') {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Enter a new password.');
        }
        if ($password === $current) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Choose a password you are not using now.');
        }
        $me->setPlainPassword($password);
        foreach ($this->validator->validate($me, null, ['PasswordUpdate']) as $violation) {
            if ($violation->getPropertyPath() === 'plainPassword') {
                $me->eraseCredentials();

                return $this->error(Response::HTTP_BAD_REQUEST, (string) $violation->getMessage());
            }
        }
        $this->userService->saveUser($me);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Two-factor status. When it is off, also a new secret and its QR code to set it up; the secret is only kept once a
     * code from the app confirms it (POST). Like Kimai, only you see your secret, and only while setting it up.
     */
    #[Route(path: '/api/frontend/profile/2fa', name: 'frontend_profile_2fa', methods: ['GET'])]
    public function twoFactor(): JsonResponse
    {
        $me = $this->security->getUser();
        if (!$me instanceof User || !$this->security->isGranted('2fa', $me)) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not set up two-factor authentication.');
        }
        if ($me->isTotpAuthenticationEnabled()) {
            return new JsonResponse(['enabled' => true]);
        }
        $activation = new TotpActivation($me, $this->totp->generateSecret());
        $qr = Builder::create()
            ->writer(new PngWriter())
            ->writerOptions([])
            ->data($this->totp->getQRContent($activation))
            ->encoding(new Encoding('UTF-8'))
            ->errorCorrectionLevel(new ErrorCorrectionLevelHigh())
            ->size(200)
            ->margin(0)
            ->roundBlockSizeMode(new RoundBlockSizeModeMargin())
            ->build();

        return new JsonResponse(['enabled' => false, 'secret' => $activation->getSecret(), 'qr' => $qr->getDataUri()]);
    }

    /** Turns two-factor on. Body: {"secret": "...", "code": "123456"}: the code must come from the app with that secret. */
    #[Route(path: '/api/frontend/profile/2fa', name: 'frontend_profile_2fa_enable', methods: ['POST'])]
    public function enableTwoFactor(Request $request): Response
    {
        $me = $this->security->getUser();
        if (!$me instanceof User || !$this->security->isGranted('2fa', $me)) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not set up two-factor authentication.');
        }
        if ($me->isTotpAuthenticationEnabled()) {
            return $this->error(Response::HTTP_CONFLICT, 'Two-factor authentication is already on.');
        }
        $body = $this->body($request);
        $secret = $body['secret'] ?? null;
        $code = preg_replace('/\s+/', '', (string) ($body['code'] ?? ''));
        if (!\is_string($secret) || !preg_match('/^[A-Z2-7]{16,128}$/', $secret)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Start the setup again.');
        }
        if (!preg_match('/^\d{6}$/', $code) || !$this->totp->checkCode(new TotpActivation($me, $secret), $code)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'That code is not right. Enter the current code from your app.');
        }
        $me->setTotpSecret($secret);
        $me->enableTotpAuthentication();
        $this->userService->saveUser($me);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Turns two-factor off, for yourself or, as a super-admin, for someone else (as in Kimai). */
    #[Route(path: '/api/frontend/profile/2fa', name: 'frontend_profile_2fa_disable', methods: ['DELETE'])]
    public function disableTwoFactor(Request $request): Response
    {
        $me = $this->security->getUser();
        $profile = $request->query->has('user') ? $this->users->find($request->query->getInt('user')) : $me;
        if (!$profile instanceof User || !$this->security->isGranted('2fa', $profile)) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not change two-factor authentication for this user.');
        }
        if ($profile->hasTotpSecret()) {
            $profile->disableTotpAuthentication();
            $this->userService->saveUser($profile);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        try {
            $body = json_decode($request->getContent() ?: '{}', true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($body) ? $body : [];
    }

    private function error(int $status, string $message): JsonResponse
    {
        return new JsonResponse(['code' => $status, 'message' => $message], $status);
    }

}
