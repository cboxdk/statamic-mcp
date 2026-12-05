<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\Feature\Routers;

use Cboxdk\StatamicMcp\Mcp\Tools\Routers\UsersRouter;
use Cboxdk\StatamicMcp\Tests\TestCase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Statamic\Facades\User;

class UsersRouterTest extends TestCase
{
    private UsersRouter $router;

    protected function setUp(): void
    {
        parent::setUp();
        $this->router = new UsersRouter;
    }

    public function test_list_users(): void
    {
        $result = $this->router->execute([
            'action' => 'list',
            'resource_type' => 'user',
        ]);

        // Users list should work
        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('items', $result['data']);
    }

    public function test_writes_return_safe_records_with_versions_matching_a_fresh_read(): void
    {
        foreach (['role', 'group', 'user'] as $type) {
            $identifier = $type === 'user' ? ['email' => 'record@example.com'] : ['handle' => 'record'];
            $data = match ($type) {
                'role' => ['title' => 'Original role', 'permissions' => ['access cp']],
                'group' => ['title' => 'Original group', 'roles' => ['record']],
                'user' => ['email' => 'record@example.com', 'name' => 'Original user', 'password' => 'not-a-real-password', 'roles' => ['record']],
            };
            $created = $this->router->execute(['action' => 'create', 'resource_type' => $type, ...($type === 'user' ? [] : $identifier), 'data' => $data]);
            $this->assertTrue($created['success'], json_encode($created));
            $record = $created['data'][$type];
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $record['version']);
            $read = $this->router->execute(['action' => 'get', 'resource_type' => $type, ...$identifier]);
            $this->assertTrue($read['success'], json_encode($read));
            $this->assertSame($read['data'][$type]['version'], $record['version']);
            $this->assertSame($type === 'user' ? 'Original user' : 'Original ' . $type, $record[$type === 'user' ? 'name' : 'title']);
            $updated = $this->router->execute(['action' => 'update', 'resource_type' => $type, ...$identifier, 'data' => [$type === 'user' ? 'name' : 'title' => 'Changed']]);
            $this->assertTrue($updated['success'], json_encode($updated));
            $this->assertNotSame($record['version'], $updated['data'][$type]['version']);
            $this->assertSame('Changed', $updated['data'][$type][$type === 'user' ? 'name' : 'title']);
            $read = $this->router->execute(['action' => 'get', 'resource_type' => $type, ...$identifier]);
            $this->assertSame($read['data'][$type]['version'], $updated['data'][$type]['version']);
            $this->assertStringNotContainsString('not-a-real-password', json_encode($created));
            $this->assertArrayNotHasKey('password', $record['data'] ?? []);
        }

        foreach (['user', 'group', 'role'] as $type) {
            $identifier = $type === 'user' ? ['email' => 'record@example.com'] : ['handle' => 'record'];
            $read = $this->router->execute(['action' => 'get', 'resource_type' => $type, ...$identifier]);
            $deleted = $this->router->execute(['action' => 'delete', 'resource_type' => $type, ...$identifier]);
            $this->assertTrue($deleted['success'], json_encode($deleted));
            $this->assertSame($read['data'][$type]['version'], $deleted['data'][$type]['version']);
            $this->assertSame('Changed', $deleted['data'][$type][$type === 'user' ? 'name' : 'title']);
        }
    }

    public function test_an_email_another_user_has_is_refused_and_both_accounts_survive(): void
    {
        User::make()->id('user-a')->email('a@example.test')->makeSuper()->save();
        User::make()->id('user-b')->email('b@example.test')->save();

        $updated = $this->router->execute(['action' => 'update', 'resource_type' => 'user', 'id' => 'user-b', 'data' => ['email' => 'a@example.test', 'name' => 'Taken']]);
        $this->assertFalse($updated['success']);
        $this->assertSame('VALIDATION', $updated['error']['code'] ?? $updated['code'] ?? null, json_encode($updated));
        $this->assertStringContainsString('already exists', $updated['errors'][0]);

        $created = $this->router->execute(['action' => 'create', 'resource_type' => 'user', 'data' => ['email' => 'a@example.test']]);
        $this->assertFalse($created['success']);
        $this->assertStringContainsString('already exists', $created['errors'][0]);

        $a = User::find('user-a');
        $b = User::find('user-b');
        $this->assertNotNull($a);
        $this->assertTrue($a->isSuper());
        $this->assertSame('a@example.test', $a->email());
        $this->assertNotNull($b);
        $this->assertSame('b@example.test', $b->email());
        $this->assertNull($b->get('name'));
        $this->assertSame('user-a', User::findByEmail('a@example.test')?->id());
    }

    public function test_passwords_follow_the_applications_password_default_rule(): void
    {
        Password::defaults(fn () => Password::min(12)->letters()->numbers());
        try {
            $created = $this->router->execute(['action' => 'create', 'resource_type' => 'user', 'data' => ['email' => 'pw@example.test', 'password' => 'only-letters']]);
            $this->assertFalse($created['success']);
            $this->assertSame('data.password', $created['error']['field'] ?? null, json_encode($created));
            $this->assertNull(User::findByEmail('pw@example.test'));

            $created = $this->router->execute(['action' => 'create', 'resource_type' => 'user', 'data' => ['email' => 'pw@example.test', 'password' => 'letters-and-1']]);
            $this->assertTrue($created['success'], json_encode($created));

            $updated = $this->router->execute(['action' => 'update', 'resource_type' => 'user', 'email' => 'pw@example.test', 'data' => ['password' => 'short-1']]);
            $this->assertFalse($updated['success']);
            $this->assertSame('data.password', $updated['error']['field'] ?? null, json_encode($updated));
            $this->assertTrue(Hash::check('letters-and-1', (string) User::findByEmail('pw@example.test')->password()));
        } finally {
            Password::$defaultCallback = null;
        }
    }

    public function test_get_user_by_email(): void
    {
        $result = $this->router->execute([
            'action' => 'get',
            'resource_type' => 'user',
            'email' => 'admin@example.com',
        ]);

        // Should fail because the test admin user doesn't exist
        if (! $result['success']) {
            $this->assertStringContainsString('User not found', $result['errors'][0]);
        } else {
            $this->assertArrayHasKey('user', $result['data']);
        }
    }

    public function test_get_role(): void
    {
        $result = $this->router->execute([
            'action' => 'get',
            'resource_type' => 'role',
            'handle' => 'super',
        ]);

        // Super role may not exist in test environment
        if (! $result['success']) {
            $this->assertStringContainsString('Role not found: super', $result['errors'][0]);
        } else {
            $this->assertArrayHasKey('role', $result['data']);
        }
    }

    public function test_invalid_type(): void
    {
        $result = $this->router->execute([
            'action' => 'list',
            'resource_type' => 'invalid',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Unknown user type: invalid', $result['errors'][0]);
    }

    public function test_invalid_action(): void
    {
        $result = $this->router->execute([
            'action' => 'invalid',
            'resource_type' => 'user',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString("Unknown action 'invalid'. Use one of: list, get", $result['errors'][0]);
    }

    public function test_missing_id_for_user_get(): void
    {
        $result = $this->router->execute([
            'action' => 'get',
            'resource_type' => 'user',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Either ID or email is required', $result['errors'][0]);
    }

    public function test_missing_handle_for_role_get(): void
    {
        $result = $this->router->execute([
            'action' => 'get',
            'resource_type' => 'role',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Role handle is required', $result['errors'][0]);
    }

    public function test_user_not_found(): void
    {
        $result = $this->router->execute([
            'action' => 'get',
            'resource_type' => 'user',
            'id' => 'nonexistent_user',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('User not found: nonexistent_user', $result['errors'][0]);
    }

    public function test_role_not_found(): void
    {
        $result = $this->router->execute([
            'action' => 'get',
            'resource_type' => 'role',
            'handle' => 'nonexistent_role',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Role not found: nonexistent_role', $result['errors'][0]);
    }

    public function test_group_not_found(): void
    {
        $result = $this->router->execute([
            'action' => 'get',
            'resource_type' => 'group',
            'handle' => 'nonexistent_group',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('User group not found: nonexistent_group', $result['errors'][0]);
    }

    public function test_create_user_missing_email(): void
    {
        $result = $this->router->execute([
            'action' => 'create',
            'resource_type' => 'user',
            'data' => ['name' => 'No Email User'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Email is required', $result['errors'][0]);
    }

    public function test_create_role_missing_handle(): void
    {
        $result = $this->router->execute([
            'action' => 'create',
            'resource_type' => 'role',
            'data' => ['title' => 'No Handle Role'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Role handle is required', $result['errors'][0]);
    }

    public function test_assign_nonexistent_role(): void
    {
        $result = $this->router->execute([
            'action' => 'assign_role',
            'resource_type' => 'user',
            'user_id' => 'testuser',
            'role_handle' => 'nonexistent_role',
        ]);

        // Wrong argument names are refused by name rather than reported as missing.
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('The assign_role action does not take user_id, role_handle', $result['errors'][0]);
    }
}
