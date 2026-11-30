<?php

namespace Tests\Unit;

use App\Http\Resources\User\TrainerResource;
use App\Models\Department;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

class TrainerResourceTest extends TestCase
{
    public function test_department_location_is_not_the_department_name(): void
    {
        $department = new Department(['name' => 'Engineering', 'location' => 'Damascus']);
        $department->id = 12;
        $user = new User();
        $user->name = 'Test Supervisor';
        $user->email = 'supervisor@example.test';
        $user->setRelation('roles', collect());
        $trainer = new Trainer();
        $trainer->setRelation('user', $user);
        $trainer->setRelation('department', $department);

        $data = (new TrainerResource($trainer))->toArray(Request::create('/'));

        $this->assertSame([
            'id' => 12,
            'name' => 'Engineering',
            'location' => 'Damascus',
        ], $data['department']);
    }
}
