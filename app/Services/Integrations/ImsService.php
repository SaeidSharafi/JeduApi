<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Integrations\ImsClientContract;
use App\Enums\System\SettingKeyEnum;
use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\User;
use Illuminate\Support\Facades\Http;

final class ImsService extends AbstractIntegrationService implements ImsClientContract
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function storeStudent(array $payload): array
    {
        $this->assertConfigured();

        if (isset($payload['civil_id']) && ! isset($payload['national_code'])) {
            $payload['national_code'] = $payload['civil_id'];
        }

        // IMS treats an absent optional field differently from an explicit null
        // (null reaches its enum normaliser), so only send what we actually have.
        $payload = array_filter($payload, static fn (mixed $value): bool => $value !== null);

        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->post('/api/v2/student', $payload);

        $this->handleHttpErrors($response, '/api/v2/student');

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function storeEnrollment(User $user, array $payload): array
    {
        $this->assertConfigured();

        $endpoint = '/api/v2/enrollment';
        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->post($endpoint.'/', $payload);

        if ($response->status() === 404 && $response->json('code') === 'student_not_found') {
            throw UnrecoverableProvisioningException::unknownLearner('IMS enrollment student was not found.', 404, [
                'http_status' => 404,
                'endpoint'    => $endpoint,
                'errorcode'   => 'student_not_found',
            ]);
        }

        $this->handleHttpErrors($response, $endpoint);

        $result = (array) ($response->json() ?? []);

        if (isset($result['data']['enrolment_id']) && ! isset($result['data']['enrollment_id'])) {
            $result['data']['enrollment_id'] = $result['data']['enrolment_id'];
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function getEnrollmentGradeReport(int $enrollmentId, string $civilId, CivilIdTypeEnum $civilIdType): array
    {
        $this->assertConfigured();

        $endpoint = "/api/v2/enrollment/{$enrollmentId}/grade";
        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->get($endpoint, [
                'civil_id'      => $civilId,
                'civil_id_type' => $civilIdType->value,
            ]);

        $this->handleHttpErrors($response, $endpoint);

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $queryParams
     * @return array<string, mixed>
     */
    public function getAttendance(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdTypeEnum, array $queryParams = []): array
    {
        $this->assertConfigured();

        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->withHeaders(['X-Teacher-Civil-Id' => $teacherCivilId])
            ->withHeaders(['X-Teacher-Civil-Id-Type' => $civilIdTypeEnum->value])
            ->get("/api/v2/teacher/course/{$courseCode}/attendance", $queryParams);

        $this->handleHttpErrors($response, "/api/v2/teacher/course/{$courseCode}/attendance");

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function storeAttendance(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdTypeEnum, array $payload): array
    {
        $this->assertConfigured();

        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->withHeaders(['X-Teacher-Civil-Id' => $teacherCivilId])
            ->withHeaders(['X-Teacher-Civil-Id-Type' => $civilIdTypeEnum->value])
            ->post("/api/v2/teacher/course/{$courseCode}/attendance", $payload);

        $this->handleHttpErrors($response, "/api/v2/teacher/course/{$courseCode}/attendance");

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateAttendance(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdTypeEnum, array $payload): array
    {
        $this->assertConfigured();

        // The IMS attendance API has no PUT: its POST action upserts the rows,
        // so an existing session is updated through the same endpoint.
        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->withHeaders(['X-Teacher-Civil-Id' => $teacherCivilId])
            ->withHeaders(['X-Teacher-Civil-Id-Type' => $civilIdTypeEnum->value])
            ->post("/api/v2/teacher/course/{$courseCode}/attendance", $payload);

        $this->handleHttpErrors($response, "/api/v2/teacher/course/{$courseCode}/attendance");

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function destroyAttendance(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdTypeEnum, array $payload): array
    {
        $this->assertConfigured();

        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->withHeaders(['X-Teacher-Civil-Id' => $teacherCivilId])
            ->withHeaders(['X-Teacher-Civil-Id-Type' => $civilIdTypeEnum->value])
            ->delete("/api/v2/teacher/course/{$courseCode}/attendance", $payload);

        $this->handleHttpErrors($response, "/api/v2/teacher/course/{$courseCode}/attendance");

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $queryParams
     * @return array<string, mixed>
     */
    public function getTeacherCourses(string $teacherCivilId, CivilIdTypeEnum $civilIdTypeEnum, array $queryParams = []): array
    {
        $this->assertConfigured();

        // Explicitly filter known query params sent to IMS
        $allowed = ['period', 'status', 'is_current', 'past', 'has_grades_enabled', 'has_attendance_enabled'];
        $params  = collect($queryParams)->only($allowed)->toArray();

        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->withHeaders(['X-Teacher-Civil-Id' => $teacherCivilId])
            ->withHeaders(['X-Teacher-Civil-Id-Type' => $civilIdTypeEnum->value])
            ->get('/api/v2/teacher/courses', $params);

        $this->handleHttpErrors($response, '/api/v2/teacher/courses');

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $queryParams
     * @return array<string, mixed>
     */
    public function getGrades(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdTypeEnum, array $queryParams = []): array
    {
        $this->assertConfigured();

        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->withHeaders(['X-Teacher-Civil-Id' => $teacherCivilId])
            ->withHeaders(['X-Teacher-Civil-Id-Type' => $civilIdTypeEnum->value])
            ->get("/api/v2/teacher/course/{$courseCode}/grade", $queryParams);

        $this->handleHttpErrors($response, "/api/v2/teacher/course/{$courseCode}/grade");

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function storeGrade(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdTypeEnum, array $payload): array
    {
        $this->assertConfigured();

        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->withHeaders(['X-Teacher-Civil-Id' => $teacherCivilId])
            ->withHeaders(['X-Teacher-Civil-Id-Type' => $civilIdTypeEnum->value])
            ->post("/api/v2/teacher/course/{$courseCode}/grade", $payload);

        $this->handleHttpErrors($response, "/api/v2/teacher/course/{$courseCode}/grade");

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function storeBulkGrades(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdTypeEnum, array $payload): array
    {
        $this->assertConfigured();

        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->withHeaders(['X-Teacher-Civil-Id' => $teacherCivilId])
            ->withHeaders(['X-Teacher-Civil-Id-Type' => $civilIdTypeEnum->value])
            ->post("/api/v2/teacher/course/{$courseCode}/grade/bulk", $payload);

        $this->handleHttpErrors($response, "/api/v2/teacher/course/{$courseCode}/grade/bulk");

        return (array) ($response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function storeEarlyLeave(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdTypeEnum, array $payload): array
    {
        $this->assertConfigured();

        $endpoint = "/api/v2/teacher/course/{$courseCode}/early-leave";

        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->withHeaders(['X-Teacher-Civil-Id' => $teacherCivilId])
            ->withHeaders(['X-Teacher-Civil-Id-Type' => $civilIdTypeEnum->value])
            ->post($endpoint, $payload);

        $this->handleHttpErrors($response, $endpoint);

        return (array) ($response->json() ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    public function destroyGrade(string $courseCode, string $teacherCivilId, CivilIdTypeEnum $civilIdTypeEnum, int $gradeId): array
    {
        $this->assertConfigured();

        $endpoint = "/api/v2/teacher/course/{$courseCode}/grade/{$gradeId}";

        $response = Http::baseUrl($this->config['base_url'])
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->acceptJson()
            ->withToken($this->config['api_key'])
            ->withHeaders(['X-Teacher-Civil-Id' => $teacherCivilId])
            ->withHeaders(['X-Teacher-Civil-Id-Type' => $civilIdTypeEnum->value])
            ->delete($endpoint);

        $this->handleHttpErrors($response, $endpoint);

        return (array) ($response->json() ?? []);
    }

    protected function getSettingKey(): SettingKeyEnum
    {
        return SettingKeyEnum::IMS;
    }

    protected function getConfigFallbackPath(): string
    {
        return 'provisioning.providers.ims';
    }

    protected function validateConfig(): bool
    {
        return ! empty($this->config['base_url']) && ! empty($this->config['api_key']);
    }
}
