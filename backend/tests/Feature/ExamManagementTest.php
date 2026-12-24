<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Exam;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExamManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->admin = User::factory()->create([
            'role_id' => Role::where('name', 'super-admin')->value('id'),
        ]);
        $this->actingAs($this->admin, 'sanctum');
        $this->course = Course::factory()->create();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Examen final',
            'duration_minutes' => 30,
            'pass_score' => 60,
            'max_attempts' => 2,
            'questions' => [
                [
                    'prompt' => 'Quelle est la capitale du Cameroun ?',
                    'type' => 'single',
                    'points' => 2,
                    'choices' => [
                        ['label' => 'Douala', 'is_correct' => false],
                        ['label' => 'Yaoundé', 'is_correct' => true],
                    ],
                ],
                [
                    'prompt' => 'Quels réseaux sont cités ?',
                    'type' => 'multiple',
                    'points' => 1,
                    'choices' => [
                        ['label' => 'Facebook', 'is_correct' => true],
                        ['label' => 'TikTok', 'is_correct' => true],
                        ['label' => 'Fax', 'is_correct' => false],
                    ],
                ],
            ],
        ], $overrides);
    }

    public function test_can_create_exam_in_draft(): void
    {
        $created = $this->postJson("/api/courses/{$this->course->id}/exams", $this->payload())
            ->assertStatus(201)
            ->json();

        $this->assertSame(Exam::STATUS_DRAFT, $created['status']);
        $this->assertEquals(60, $created['pass_score']);
        $this->assertSame(2, $created['max_attempts']);
        $this->assertCount(2, $created['questions']);
        $this->assertCount(2, $created['questions'][0]['choices']);
        $this->assertCount(3, $created['questions'][1]['choices']);
        $this->assertTrue($created['questions'][0]['choices'][1]['is_correct']);

        $this->assertDatabaseHas('exams', [
            'id' => $created['id'],
            'course_id' => $this->course->id,
            'status' => Exam::STATUS_DRAFT,
        ]);
    }

    public function test_publish_refused_when_question_has_no_correct_answer(): void
    {
        $created = $this->postJson("/api/courses/{$this->course->id}/exams", $this->payload([
            'questions' => [[
                'prompt' => 'Question sans bonne réponse',
                'type' => 'multiple',
                'choices' => [
                    ['label' => 'A', 'is_correct' => false],
                    ['label' => 'B', 'is_correct' => false],
                ],
            ]],
        ]))->assertStatus(201)->json();

        $this->postJson("/api/exams/{$created['id']}/publish")
            ->assertStatus(422);

        $this->assertDatabaseHas('exams', ['id' => $created['id'], 'status' => Exam::STATUS_DRAFT]);
    }

    public function test_publish_refused_when_single_question_has_multiple_correct_answers(): void
    {
        $created = $this->postJson("/api/courses/{$this->course->id}/exams", $this->payload([
            'questions' => [[
                'prompt' => 'Question à choix unique',
                'type' => 'single',
                'choices' => [
                    ['label' => 'A', 'is_correct' => true],
                    ['label' => 'B', 'is_correct' => true],
                ],
            ]],
        ]))->assertStatus(201)->json();

        $this->postJson("/api/exams/{$created['id']}/publish")
            ->assertStatus(422);
    }

    public function test_can_publish_valid_exam_and_modification_is_refused_afterwards(): void
    {
        $created = $this->postJson("/api/courses/{$this->course->id}/exams", $this->payload())
            ->assertStatus(201)
            ->json();

        $published = $this->postJson("/api/exams/{$created['id']}/publish")
            ->assertOk()
            ->json();
        $this->assertSame(Exam::STATUS_PUBLISHED, $published['status']);

        $this->putJson("/api/exams/{$created['id']}", $this->payload(['title' => 'Modifié']))
            ->assertStatus(422);
    }

    public function test_can_update_draft_exam(): void
    {
        $created = $this->postJson("/api/courses/{$this->course->id}/exams", $this->payload())
            ->assertStatus(201)
            ->json();

        $updated = $this->putJson("/api/exams/{$created['id']}", $this->payload([
            'title' => 'Examen corrigé',
            'questions' => [[
                'prompt' => 'Nouvelle question ?',
                'type' => 'single',
                'points' => 3,
                'choices' => [
                    ['label' => 'Oui', 'is_correct' => true],
                    ['label' => 'Non', 'is_correct' => false],
                ],
            ]],
        ]))->assertOk()->json();

        $this->assertSame('Examen corrigé', $updated['title']);
        $this->assertCount(1, $updated['questions']);
        $this->assertSame('Nouvelle question ?', $updated['questions'][0]['prompt']);
    }

    public function test_exam_saves_optional_duration_question_times_and_images(): void
    {
        $payload = $this->payload(['duration_minutes' => null, 'default_question_seconds' => 45]);
        $payload['questions'][0]['time_limit_seconds'] = 20;
        $payload['questions'][0]['images'] = ['https://exemple.test/q.png'];
        $payload['questions'][0]['choices'][1]['images'] = ['https://exemple.test/c.png'];

        $created = $this->postJson("/api/courses/{$this->course->id}/exams", $payload)->assertStatus(201)->json();

        $this->assertNull($created['duration_minutes']);
        $this->assertSame(45, $created['default_question_seconds']);
        $this->assertSame(20, $created['questions'][0]['time_limit_seconds']);
        $this->assertNull($created['questions'][1]['time_limit_seconds']);
        $this->assertSame(['https://exemple.test/q.png'], $created['questions'][0]['images']);
        $this->assertSame(['https://exemple.test/c.png'], $created['questions'][0]['choices'][1]['images']);

        $bad = $this->payload();
        $bad['questions'][0]['images'] = ['javascript:alert(1)'];
        $this->postJson("/api/courses/{$this->course->id}/exams", $bad)->assertStatus(422);
        $this->postJson("/api/courses/{$this->course->id}/exams", $this->payload(['default_question_seconds' => 2]))->assertStatus(422);
    }

    public function test_user_without_permission_cannot_manage_exams(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum');

        $this->getJson("/api/courses/{$this->course->id}/exams")->assertStatus(403);
        $this->postJson("/api/courses/{$this->course->id}/exams", $this->payload())->assertStatus(403);
    }
}
