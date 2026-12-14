<?php

namespace KimaiPlugin\FrontendAuthBundle\Controller;

use App\Entity\AccessToken;
use App\Entity\Role;
use App\Entity\RolePermission;
use App\Entity\User;
use App\Event\PermissionSectionsEvent;
use App\Event\PermissionsEvent;
use App\Model\PermissionSection;
use App\Repository\AccessTokenRepository;
use App\Repository\Query\UserQuery;
use App\Repository\RoleRepository;
use App\Repository\TimesheetRepository;
use App\Repository\UserRepository;
use App\Security\RolePermissionManager;
use App\Security\RoleService;
use App\User\PermissionService;
use App\User\UserService;
use App\Validator\Constraints\RoleName;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The parts of Kimai's user, role and permission pages that its API leaves out: deleting a user (moving their times
 * to someone else), setting a password, API tokens, and the role and permission screen. Each route checks the same
 * permission Kimai's own page checks. Under /api, so the user is signed in from the Bearer token.
 */
final class UserAdminController
{
    public function __construct(
        private readonly Security $security,
        private readonly UserRepository $users,
        private readonly UserService $userService,
        private readonly TimesheetRepository $timesheets,
        private readonly AccessTokenRepository $accessTokens,
        private readonly RoleRepository $roles,
        private readonly RoleService $roleService,
        private readonly RolePermissionManager $permissions,
        private readonly PermissionService $permissionService,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly ValidatorInterface $validator,
    ) {
    }

    // ---- users ---------------------------------------------------------------------------------------------------

    /** What deleting would remove: {"records": 12, "duration": 43200}, and whether it is allowed. */
    #[Route(path: '/api/frontend/users/{id}/statistics', name: 'frontend_user_statistics', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function statistics(int $id): JsonResponse
    {
        $user = $this->users->find($id);
        if (!$user instanceof User || !$this->security->isGranted('view', $user)) {
            return $this->error(Response::HTTP_NOT_FOUND, 'No such user.');
        }
        $stats = $this->timesheets->getUserStatistics($user);

        return new JsonResponse([
            'records' => $stats->getRecordsTotal(),
            'duration' => $stats->getDurationTotal(),
            'canDelete' => $this->security->isGranted('delete', $user),
        ]);
    }

    /** Deletes a user. Body: {"replaceWith": 3} moves their times to that user; leave it out to delete their times too. */
    #[Route(path: '/api/frontend/users/{id}', name: 'frontend_user_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function deleteUser(int $id, Request $request): Response
    {
        $user = $this->users->find($id);
        if (!$user instanceof User) {
            return $this->error(Response::HTTP_NOT_FOUND, 'No such user.');
        }
        if (!$this->security->isGranted('delete', $user)) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not delete this user.');
        }
        $body = $this->body($request);
        $replace = null;
        if (isset($body['replaceWith'])) {
            $replace = $this->users->find((int) $body['replaceWith']);
            if (!$replace instanceof User || $replace->getId() === $user->getId()) {
                return $this->error(Response::HTTP_BAD_REQUEST, 'Choose another user to take over the times.');
            }
        }
        $this->userService->deleteUser($user, $replace);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Sets a new password. Body: {"password": "..."}. Kimai's password rules apply. */
    #[Route(path: '/api/frontend/users/{id}/password', name: 'frontend_user_password', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function password(int $id, Request $request): Response
    {
        $user = $this->users->find($id);
        if (!$user instanceof User) {
            return $this->error(Response::HTTP_NOT_FOUND, 'No such user.');
        }
        if (!$this->security->isGranted('password', $user)) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not change this password.');
        }
        // your own password needs the current one: /api/frontend/profile/password
        if ($user->getId() === $this->security->getUser()?->getId()) {
            return $this->error(Response::HTTP_FORBIDDEN, 'Change your own password under My profile, with your current password.');
        }
        $password = $this->body($request)['password'] ?? null;
        if (!\is_string($password)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Enter a password.');
        }
        $user->setPlainPassword($password);
        $violations = $this->validator->validate($user, null, ['PasswordUpdate']);
        foreach ($violations as $violation) {
            if ($violation->getPropertyPath() === 'plainPassword') {
                $user->eraseCredentials();

                return $this->error(Response::HTTP_BAD_REQUEST, (string) $violation->getMessage());
            }
        }
        $this->userService->saveUser($user);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** A user's API tokens (the secret itself is never sent again after creation). */
    #[Route(path: '/api/frontend/users/{id}/tokens', name: 'frontend_user_tokens', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function tokens(int $id): JsonResponse
    {
        $user = $this->users->find($id);
        if (!$user instanceof User || !$this->security->isGranted('api-token', $user)) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not see these tokens.');
        }

        return new JsonResponse(array_map(fn (AccessToken $t) => $this->token($t), $this->accessTokens->findForUser($user)));
    }

    /** Creates an API token. Body: {"name": "...", "expiresAt": "YYYY-MM-DD" | null}. The answer holds the secret, once. */
    #[Route(path: '/api/frontend/users/{id}/tokens', name: 'frontend_user_token_create', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function createToken(int $id, Request $request): JsonResponse
    {
        $user = $this->users->find($id);
        if (!$user instanceof User || !$this->security->isGranted('api-token', $user)) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not create tokens for this user.');
        }
        $body = $this->body($request);
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 50) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Give the token a name of up to 50 characters.');
        }
        $token = new AccessToken($user, substr(bin2hex(random_bytes(100)), 0, 25));
        $token->setName($name);
        if (\is_string($body['expiresAt'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $body['expiresAt'])) {
            $expires = new \DateTimeImmutable($body['expiresAt'] . ' 23:59:59', new \DateTimeZone($user->getTimezone()));
            if ($expires <= new \DateTimeImmutable()) {
                return $this->error(Response::HTTP_BAD_REQUEST, 'The expiry date must be in the future.');
            }
            $token->setExpiresAt($expires);
        }
        $this->accessTokens->saveAccessToken($token);

        return new JsonResponse($this->token($token) + ['secret' => $token->getToken()], Response::HTTP_CREATED);
    }

    /**
     * The people whose time entries you may see, for user pickers such as the calendar's: everyone for admins, the
     * members of the teams you lead for team leads, and always yourself. The same check Kimai's timesheet API makes
     * (access_user), so the list matches what it will show. Kimai's /api/users needs view_user, which team leads lack.
     */
    #[Route(path: '/api/frontend/timesheet-users', name: 'frontend_timesheet_users', methods: ['GET'])]
    public function timesheetUsers(): JsonResponse
    {
        $me = $this->security->getUser();
        if (!$me instanceof User) {
            return $this->error(Response::HTTP_UNAUTHORIZED, 'Not signed in.');
        }
        $people = [$me];
        if ($this->security->isGranted('view_other_timesheet')) {
            // active users only (the query's default)
            $query = new UserQuery();
            foreach ($this->users->getUsersForQuery($query) as $user) {
                if ($user->getId() !== $me->getId() && $this->security->isGranted('access_user', $user)) {
                    $people[] = $user;
                }
            }
        }
        usort($people, fn (User $a, User $b) => strcasecmp($a->getDisplayName(), $b->getDisplayName()));

        return new JsonResponse(array_map(fn (User $u) => [
            'id' => $u->getId(),
            'username' => $u->getUserIdentifier(),
            'alias' => $u->getAlias(),
            'color' => $u->getColor(),
        ], $people));
    }

    // ---- roles and permissions ---------------------------------------------------------------------------------

    /** The permissions the signed-in user has, from their roles: ["create_other_timesheet", ...]. Used to show or hide buttons; Kimai still checks every call. */
    #[Route(path: '/api/frontend/permissions', name: 'frontend_my_permissions', methods: ['GET'])]
    public function myPermissions(): JsonResponse
    {
        $me = $this->security->getUser();
        if (!$me instanceof User) {
            return $this->error(Response::HTTP_UNAUTHORIZED, 'Not signed in.');
        }

        return new JsonResponse(array_values(array_filter($this->permissions->getPermissions(), fn (string $p) => $this->permissions->hasRolePermission($me, $p))));
    }

    /**
     * Kimai's role and permission screen: the roles (most powerful first, custom ones last) with their users, and
     * every permission in Kimai's sections with which roles have it.
     */
    #[Route(path: '/api/frontend/roles', name: 'frontend_roles', methods: ['GET'])]
    public function rolesList(): JsonResponse
    {
        if (!$this->security->isGranted('role_permissions')) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not manage roles.');
        }

        // like Kimai's page: put the built-in roles into the table on first use
        $all = $this->roles->findAll();
        $names = array_map(fn (Role $r) => strtoupper((string) $r->getName()), $all);
        foreach ($this->roleService->getAvailableNames() as $name) {
            if (!\in_array($name, $names, true)) {
                $role = new Role();
                $role->setName($name);
                $this->roles->saveRole($role);
                $all[] = $role;
                $names[] = $name;
            }
        }

        $ordered = ['ROLE_SUPER_ADMIN' => null, 'ROLE_ADMIN' => null, 'ROLE_TEAMLEAD' => null, 'ROLE_USER' => null];
        foreach ($all as $role) {
            $ordered[(string) $role->getName()] = $role;
        }
        $userRole = $ordered['ROLE_USER'];
        unset($ordered['ROLE_USER']);
        $ordered['ROLE_USER'] = $userRole;
        $ordered = array_filter($ordered);

        $people = $this->users->getUsersForQuery(new UserQuery());
        $system = $this->roleService->getSystemRoles();
        $roles = [];
        foreach ($ordered as $name => $role) {
            $members = [];
            foreach ($people as $person) {
                if ($person->hasRole($name)) {
                    $members[] = ['id' => $person->getId(), 'username' => $person->getUserIdentifier(), 'alias' => $person->getAlias(), 'color' => $person->getColor(), 'initials' => $person->getInitials()];
                }
            }
            $roles[] = ['id' => $role->getId(), 'name' => $name, 'system' => \in_array($name, $system, true), 'users' => $members];
        }

        $sections = [];
        foreach ($this->sortedPermissions() as $title => $list) {
            $rows = [];
            foreach ($list as $permission) {
                $granted = [];
                foreach (array_keys($ordered) as $name) {
                    if ($this->permissions->hasPermission($name, $permission)) {
                        $granted[] = $name;
                    }
                }
                $rows[] = ['name' => $permission, 'roles' => $granted];
            }
            if ($rows !== []) {
                $sections[] = ['title' => $title, 'permissions' => $rows];
            }
        }

        return new JsonResponse([
            'roles' => $roles,
            'sections' => $sections,
            // the super admin always keeps these, so the page stays usable
            'locked' => array_keys(RolePermissionManager::SUPER_ADMIN_PERMISSIONS),
        ]);
    }

    /** Creates a role. Body: {"name": "ROLE_ACCOUNTANT"} (A–Z and _, at least 5 characters). */
    #[Route(path: '/api/frontend/roles', name: 'frontend_role_create', methods: ['POST'])]
    public function createRole(Request $request): JsonResponse
    {
        if (!$this->security->isGranted('role_permissions')) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not manage roles.');
        }
        $name = strtoupper(trim(str_replace([' ', '-'], '_', (string) ($this->body($request)['name'] ?? ''))));
        if ($name !== '' && !str_starts_with($name, 'ROLE_')) {
            $name = 'ROLE_' . $name;
        }
        foreach ($this->validator->validate($name, [new NotBlank(), new RoleName()]) as $violation) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Use letters A–Z and _ only, at least 5 characters, and a name not in use. ' . $violation->getMessage());
        }
        $role = new Role();
        $role->setName($name);
        foreach ($this->validator->validate($role) as $violation) {
            return $this->error(Response::HTTP_BAD_REQUEST, (string) $violation->getMessage());
        }
        $this->roles->saveRole($role);

        return new JsonResponse(['id' => $role->getId(), 'name' => $role->getName()], Response::HTTP_CREATED);
    }

    /** Grants or takes away one permission. Body: {"permission": "view_user", "allowed": true}. */
    #[Route(path: '/api/frontend/roles/{id}/permissions', name: 'frontend_role_permission', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function setPermission(int $id, Request $request): JsonResponse
    {
        if (!$this->security->isGranted('role_permissions')) {
            return $this->error(Response::HTTP_FORBIDDEN, 'You may not manage roles.');
        }
        $role = $this->roles->find($id);
        if (!$role instanceof Role) {
            return $this->error(Response::HTTP_NOT_FOUND, 'No such role.');
        }
        $body = $this->body($request);
        $name = $body['permission'] ?? null;
        $allowed = $body['allowed'] ?? null;
        if (!\is_string($name) || !\is_bool($allowed) || !$this->permissions->isRegisteredPermission($name)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'Unknown permission.');
        }
        if (!$allowed && $role->getName() === User::ROLE_SUPER_ADMIN && \array_key_exists($name, RolePermissionManager::SUPER_ADMIN_PERMISSIONS)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'The super admin always keeps this permission.');
        }
        $permission = $this->permissionService->findRolePermission($role, $name);
        if ($permission === null) {
            $permission = new RolePermission();
            $permission->setRole($role);
            $permission->setPermission($name);
        }
        $permission->setAllowed($allowed);
        $this->permissionService->saveRolePermission($permission);

        return new JsonResponse(['permission' => $name, 'allowed' => $allowed]);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** Kimai's permission sections, in the order its page shows them (plugins may add their own). */
    private function sortedPermissions(): array
    {
        $order = [
            new PermissionSection('Export', '_export'),
            new PermissionSection('Invoice', '_invoice'),
            new PermissionSection('Teams', '_team'),
            new PermissionSection('Tags', '_tag'),
            new PermissionSection('User profile (other)', '_other_profile'),
            new PermissionSection('User profile (own)', '_own_profile'),
            new PermissionSection('User', '_user'),
            new PermissionSection('Customer', '_customer'),
            new PermissionSection('Customer (team member)', '_team_customer'),
            new PermissionSection('Customer (team leader)', '_teamlead_customer'),
            new PermissionSection('Project', '_project'),
            new PermissionSection('Project (team member)', '_team_project'),
            new PermissionSection('Project (team leader)', '_teamlead_project'),
            new PermissionSection('Activity', '_activity'),
            new PermissionSection('Activity (team member)', '_team_activity'),
            new PermissionSection('Activity (team leader)', '_teamlead_activity'),
            new PermissionSection('Timesheet', '_timesheet'),
            new PermissionSection('Timesheet (other)', '_other_timesheet'),
            new PermissionSection('Timesheet (own)', '_own_timesheet'),
            new PermissionSection('Reporting', '_reporting'),
        ];
        $event = new PermissionSectionsEvent();
        foreach ($order as $section) {
            $event->addSection($section);
        }
        $this->dispatcher->dispatch($event);

        $sorted = [];
        foreach ($event->getSections() as $section) {
            $sorted[$section->getTitle()] = []; // @phpstan-ignore method.deprecatedInterface
        }
        $other = [];
        foreach ($this->permissions->getPermissions() as $permission) {
            $found = false;
            foreach (array_reverse($event->getSections()) as $section) {
                if ($section->filter($permission)) { // @phpstan-ignore method.deprecatedInterface
                    $sorted[$section->getTitle()][] = $permission; // @phpstan-ignore method.deprecatedInterface
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $other[] = $permission;
            }
        }
        ksort($sorted);
        $sorted['Other'] = $other;

        $permissionsEvent = new PermissionsEvent();
        foreach ($sorted as $title => $list) {
            $permissionsEvent->addPermissions($title, $list);
        }
        $this->dispatcher->dispatch($permissionsEvent);

        return $permissionsEvent->getPermissions();
    }

    private function token(AccessToken $t): array
    {
        return [
            'id' => $t->getId(),
            'name' => $t->getName(),
            'lastUsage' => $t->getLastUsage()?->format(\DATE_ATOM),
            'expiresAt' => $t->getExpiresAt()?->format(\DATE_ATOM),
            'valid' => $t->isValid(),
        ];
    }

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
