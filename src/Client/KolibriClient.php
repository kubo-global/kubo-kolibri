<?php

namespace KuboKolibri\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class KolibriClient
{
    private Client $http;
    private string $baseUrl;
    private ?string $csrfToken = null;

    public function __construct(string $baseUrl, string $username, string $password)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->http = new Client([
            'base_uri' => $this->baseUrl,
            'timeout' => 10,
            'cookies' => true,
        ]);

        if ($username && $password) {
            $this->authenticate($username, $password);
        }
    }

    // =========================================================================
    // Authentication
    // =========================================================================

    private function authenticate(string $username, string $password): void
    {
        try {
            $this->http->post('/api/auth/session/', [
                'json' => [
                    'username' => $username,
                    'password' => $password,
                    'facility' => $this->getDefaultFacilityId(),
                ],
            ]);

            // Extract CSRF token from cookies (Kolibri uses kolibri_csrftoken)
            $cookieJar = $this->http->getConfig('cookies');
            foreach ($cookieJar as $cookie) {
                if (str_contains($cookie->getName(), 'csrf')) {
                    $this->csrfToken = $cookie->getValue();
                    break;
                }
            }
        } catch (GuzzleException $e) {
            // Auth failed — the client still works for public endpoints, but every
            // authenticated call downstream will quietly return empty. Log it so a
            // misconfigured/unreachable Kolibri is diagnosable instead of silent.
            $this->logFailure('authentication', $e);
        }
    }

    private function getDefaultFacilityId(): ?string
    {
        try {
            $response = $this->http->get('/api/auth/facility/');
            $facilities = json_decode($response->getBody()->getContents(), true);
            return $facilities[0]['id'] ?? null;
        } catch (GuzzleException $e) {
            $this->logFailure('facility lookup', $e);
            return null;
        }
    }

    /**
     * Open a Kolibri session for a specific learner, server-side, and return the
     * resulting session cookies. Uses a throwaway cookie jar so it never disturbs
     * this client's own (admin) session.
     *
     * This is how the SSO bridge should work: KUBO authenticates the learner
     * against Kolibri and hands the browser only the resulting session cookie —
     * the learner's password never reaches the browser.
     *
     * @return array{kolibri: string, kolibri_csrftoken: ?string}|null  null on failure
     */
    public function openSession(string $username, string $password, ?string $facilityId = null): ?array
    {
        $jar = new \GuzzleHttp\Cookie\CookieJar();

        try {
            $this->http->post('/api/auth/session/', [
                'json' => array_filter([
                    'username' => $username,
                    'password' => $password,
                    'facility' => $facilityId,
                ], fn ($v) => $v !== null),
                'cookies' => $jar,
            ]);
        } catch (GuzzleException $e) {
            // Bad credentials or an unreachable Kolibri both land here.
            $this->logFailure('learner session', $e);
            return null;
        }

        $session = null;
        $csrf = null;
        foreach ($jar as $cookie) {
            if ($cookie->getName() === 'kolibri') {
                $session = $cookie->getValue();
            } elseif (str_contains($cookie->getName(), 'csrf')) {
                $csrf = $cookie->getValue();
            }
        }

        return $session ? ['kolibri' => $session, 'kolibri_csrftoken' => $csrf] : null;
    }

    /**
     * Ask Kolibri for a session that belongs to a learner, as the admin this
     * client is signed in as, without knowing the learner's password. Needs the
     * kolibri-delegated-session-plugin (kolibri-plugin/ in this repo) enabled in
     * Kolibri. The client's own (admin) session is untouched.
     *
     * @return array{kolibri: string, kolibri_csrftoken: ?string}
     *
     * @throws DelegatedSessionUnavailable
     */
    public function openDelegatedSession(string $kolibriUserId): array
    {
        try {
            $response = $this->http->post('/delegated-session/api/session/', [
                'json' => ['user' => $kolibriUserId],
                'headers' => array_filter(['X-CSRFToken' => $this->csrfToken]),
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new DelegatedSessionUnavailable(DelegatedSessionUnavailable::UNREACHABLE, $e);
        }

        $answer = json_decode((string) $response->getBody(), true);
        if (!empty($answer['session']['value'])) {
            return [
                'kolibri' => $answer['session']['value'],
                'kolibri_csrftoken' => $answer['csrf']['token'] ?? null,
            ];
        }

        // The plugin refuses with an error id. A 404 without one is Kolibri's own
        // "no such page": the plugin is not there.
        throw new DelegatedSessionUnavailable($answer[0]['id'] ?? ($response->getStatusCode() === 404
            ? DelegatedSessionUnavailable::NOT_INSTALLED
            : DelegatedSessionUnavailable::UNEXPECTED_ANSWER));
    }

    /**
     * The Kolibri user a session belongs to, or null when it is not signed in.
     *
     * @param  array{kolibri: string, kolibri_csrftoken: ?string}  $session
     */
    public function sessionUserId(array $session): ?string
    {
        return $this->asLearner($session, 'PUT')['user_id'] ?? null;
    }

    /**
     * Sign a session out in Kolibri.
     *
     * @param  array{kolibri: string, kolibri_csrftoken: ?string}  $session
     */
    public function endSession(array $session): void
    {
        $this->asLearner($session, 'DELETE');
    }

    /** Call Kolibri's session endpoint with a learner's cookies instead of the admin's. */
    private function asLearner(array $session, string $method): ?array
    {
        try {
            $response = $this->http->request($method, '/api/auth/session/current/', [
                'cookies' => \GuzzleHttp\Cookie\CookieJar::fromArray(
                    array_filter($session),
                    parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost',
                ),
                'headers' => array_filter(['X-CSRFToken' => $session['kolibri_csrftoken'] ?? null]),
            ]);

            return json_decode((string) $response->getBody(), true);
        } catch (GuzzleException $e) {
            $this->logFailure("{$method} learner session", $e);

            return null;
        }
    }

    /**
     * Record a completed exercise attempt in Kolibri, as the learner, through the
     * supported progress-tracking API — the same endpoint Kolibri's own frontend
     * uses. Drives a session start and one update carrying $correct correct and
     * $wrong incorrect interactions, so the resulting attempt/summary/mastery logs
     * are real and readable back through fetchExerciseScore.
     *
     * This is for seeding and integration tests — a way to put genuine Kolibri
     * progress in place without a human solving Perseus by hand — not a production
     * teaching path. Returns false on any Kolibri error so callers can fall back.
     *
     * @param  array{kolibri: string, kolibri_csrftoken: ?string}  $session  a learner session from openSession()
     * @param  array{type: string, n?: int, m?: int}  $masteryModel  the node's assessmentmetadata mastery_model
     * @param  string[]  $itemIds  the node's assessment_item_ids
     */
    public function recordExerciseCompletion(
        array $session,
        string $nodeId,
        string $contentId,
        string $channelId,
        array $masteryModel,
        array $itemIds,
        int $correct,
        int $wrong = 0,
    ): bool {
        if (empty($session['kolibri']) || count($itemIds) < ($correct + $wrong)) {
            return false;
        }

        $http = new Client([
            'base_uri' => $this->baseUrl,
            'timeout' => 15,
            'connect_timeout' => 5,
            'http_errors' => false,
        ]);
        $headers = [
            'Cookie' => "kolibri={$session['kolibri']}; kolibri_csrftoken={$session['kolibri_csrftoken']}",
            'X-CSRFToken' => $session['kolibri_csrftoken'],
            'Referer' => $this->baseUrl.'/',
        ];

        try {
            $start = $http->post('/api/logger/trackprogress/', [
                'headers' => $headers,
                'json' => [
                    'node_id' => $nodeId,
                    'content_id' => $contentId,
                    'channel_id' => $channelId,
                    'kind' => 'exercise',
                    'mastery_model' => $masteryModel,
                ],
            ]);
            if ($start->getStatusCode() !== 200) {
                return false;
            }
            $sessionId = json_decode($start->getBody()->getContents(), true)['session_id'] ?? null;
            if (! $sessionId) {
                return false;
            }

            // Wrong answers first, correct ones last: an "m of n" mastery model looks
            // at the most recent n attempts, so the run only completes if the tail is
            // correct. This lets a caller ask for a sub-100% score and still master.
            $interactions = [];
            $items = array_values($itemIds);
            $total = $correct + $wrong;
            for ($i = 0; $i < $total; $i++) {
                $isCorrect = $i >= $wrong;
                $interactions[] = [
                    'item' => $items[$i],
                    'correct' => $isCorrect ? 1.0 : 0.0,
                    'complete' => true,
                    'time_spent' => 8.0,
                    'answer' => ['seeded' => true],
                ];
            }

            $update = $http->put("/api/logger/trackprogress/{$sessionId}/", [
                'headers' => $headers,
                'json' => [
                    'progress' => 1.0,
                    'time_spent_delta' => (float) (($correct + $wrong) * 10),
                    'interactions' => $interactions,
                ],
            ]);

            return $update->getStatusCode() === 200;
        } catch (GuzzleException $e) {
            $this->logFailure('record exercise completion', $e);

            return false;
        }
    }

    // =========================================================================
    // Channels
    // =========================================================================

    public function getChannels(): Collection
    {
        return $this->get('/api/content/channel/');
    }

    public function getChannel(string $channelId): ?array
    {
        return $this->get("/api/content/channel/{$channelId}/")->first();
    }

    // =========================================================================
    // Content Nodes
    // =========================================================================

    public function getContentNode(string $nodeId): ?array
    {
        $results = $this->get("/api/content/contentnode/{$nodeId}/");
        return $results->isNotEmpty() ? $results->first() : null;
    }

    public function getContentNodes(array $filters = []): Collection
    {
        return $this->get('/api/content/contentnode/', $filters);
    }

    public function getChildNodes(string $parentId): Collection
    {
        return $this->getContentNodes(['parent' => $parentId]);
    }

    public function getContentTree(string $nodeId, int $depth = 2): ?array
    {
        $results = $this->get("/api/content/contentnode_tree/{$nodeId}/", [
            'depth' => $depth,
        ]);
        return $results->isNotEmpty() ? $results->first() : null;
    }

    public function searchContent(string $query, array $filters = []): Collection
    {
        return $this->get('/api/content/contentnode_search/', array_merge(
            ['search' => $query],
            $filters
        ));
    }

    public function getExercisesForTopic(string $topicNodeId): Collection
    {
        return $this->getContentNodes([
            'parent' => $topicNodeId,
            'kind' => 'exercise',
        ]);
    }

    public function getVideosForTopic(string $topicNodeId): Collection
    {
        return $this->getContentNodes([
            'parent' => $topicNodeId,
            'kind' => 'video',
        ]);
    }

    // =========================================================================
    // Provisioning
    // =========================================================================

    public function createFacility(string $name): ?array
    {
        return $this->post('/api/auth/facility/', [
            'name' => $name,
        ]);
    }

    public function listFacilities(): array
    {
        try {
            $response = $this->http->get('/api/auth/facility/');
            return json_decode($response->getBody()->getContents(), true) ?: [];
        } catch (GuzzleException $e) {
            $this->logFailure('list facilities', $e);
            return [];
        }
    }

    public function createClassroom(string $facilityId, string $name): ?array
    {
        return $this->post('/api/auth/classroom/', [
            'name' => $name,
            'parent' => $facilityId,
        ]);
    }

    /**
     * An existing classroom in the facility by exact name, or null. Lets the
     * provisioner reuse a classroom instead of failing on Kolibri's duplicate-name
     * rejection when the KUBO database was reset but Kolibri was not.
     */
    public function findClassroomByName(string $facilityId, string $name): ?array
    {
        return $this->get('/api/auth/classroom/', ['parent' => $facilityId])
            ->firstWhere('name', $name);
    }

    public function createLearner(string $facilityId, string $username, string $fullName, string $password): ?array
    {
        return $this->post('/api/auth/facilityuser/', [
            'username' => $username,
            'full_name' => $fullName,
            'password' => $password,
            'facility' => $facilityId,
        ]);
    }

    public function findFacilityUserByUsername(string $facilityId, string $username): ?array
    {
        return $this->get('/api/auth/facilityuser/', ['search' => $username, 'facility' => $facilityId])
            ->firstWhere('username', $username);
    }

    public function deleteFacilityUser(string $userId): void
    {
        $this->delete("/api/auth/facilityuser/{$userId}/");
    }

    public function addToClassroom(string $userId, string $classroomId): ?array
    {
        return $this->post('/api/auth/membership/', [
            'user' => $userId,
            'collection' => $classroomId,
        ]);
    }

    public function deleteLesson(string $lessonId): void
    {
        $this->delete("/api/lessons/lesson/{$lessonId}/");
    }

    public function createLesson(string $classroomId, string $title, array $resources, string $createdBy, array $learnerIds = []): ?array
    {
        $payload = [
            'title' => $title,
            'collection' => $classroomId,
            'resources' => $resources,
            'created_by' => $createdBy,
            'is_active' => true,
        ];

        if (!empty($learnerIds)) {
            $payload['learner_ids'] = $learnerIds;
            $payload['assigned_kind'] = 'individual';
        }

        return $this->post('/api/lessons/lesson/', $payload);
    }

    // =========================================================================
    // Progress & Attempt Logs
    // =========================================================================

    public function getProgressForUser(string $userId, array $contentIds = []): Collection
    {
        $params = [];
        if (!empty($contentIds)) {
            $params['content_id_in'] = implode(',', $contentIds);
        }

        return $this->get("/api/logger/contentsummarylog/", array_merge(
            ['user_id' => $userId],
            $params,
        ));
    }

    public function getAttemptLogs(string $userId, string $contentId): Collection
    {
        return $this->get('/api/logger/attemptlog/', [
            'user' => $userId,
            'content' => $contentId,
        ]);
    }

    /**
     * Fetch exercise scores from Kolibri's attempt logs for a specific user/content,
     * filtered to attempts since a given timestamp.
     *
     * @return array{total_questions: int, correct_answers: int, wrong_answers: int, score: float}
     */
    public function fetchExerciseScore(string $userId, string $contentId, \DateTimeInterface $since): array
    {
        $attempts = $this->getAttemptLogs($userId, $contentId);

        $sinceUnix = $since->getTimestamp();

        $filtered = $attempts->filter(function ($attempt) use ($sinceUnix) {
            $ts = $attempt['start_timestamp'] ?? '';
            if (!$ts) return false;
            try {
                return (new \DateTimeImmutable($ts))->getTimestamp() >= $sinceUnix;
            } catch (\Exception $e) {
                return false;
            }
        });

        $total = $filtered->count();
        $correct = $filtered->filter(fn ($a) => ($a['correct'] ?? 0) == 1)->count();
        $wrong = $total - $correct;

        return [
            'total_questions' => $total,
            'correct_answers' => $correct,
            'wrong_answers' => $wrong,
            'score' => $total > 0 ? round(($correct / $total) * 100, 2) : 0,
        ];
    }

    public function getAllAttemptLogs(string $contentId): Collection
    {
        return $this->get('/api/logger/attemptlog/', [
            'content' => $contentId,
        ]);
    }

    public function getContentSessionLogs(string $userId, string $contentId): Collection
    {
        return $this->get('/api/logger/contentsessionlog/', [
            'user_id' => $userId,
            'content_id' => $contentId,
        ]);
    }

    public function getMasteryLogs(string $userId, string $contentId): Collection
    {
        return $this->get('/api/logger/masterylog/', [
            'user' => $userId,
            'summarylog__content_id' => $contentId,
        ]);
    }

    // =========================================================================
    // URLs
    // =========================================================================

    public function renderUrl(string $nodeId): string
    {
        return "{$this->baseUrl}/learn/#/topics/c/{$nodeId}";
    }

    public function proxyRenderUrl(string $nodeId): string
    {
        return "/kolibri-proxy/learn/#/topics/c/{$nodeId}";
    }

    // =========================================================================
    // HTTP
    // =========================================================================

    public function get(string $path, array $params = []): Collection
    {
        try {
            $options = [];
            if (!empty($params)) {
                $options['query'] = $params;
            }
            $response = $this->http->get($path, $options);
            $data = json_decode($response->getBody()->getContents(), true);

            // Handle paginated responses
            if (isset($data['results'])) {
                return collect($data['results']);
            }

            // Single object response
            if (isset($data['id'])) {
                return collect([$data]);
            }

            return collect($data);
        } catch (GuzzleException $e) {
            $this->logFailure("GET {$path}", $e);
            return collect();
        }
    }

    private function post(string $path, array $data = []): ?array
    {
        try {
            $options = ['json' => $data];
            if ($this->csrfToken) {
                $options['headers']['X-CSRFToken'] = $this->csrfToken;
            }

            $response = $this->http->post($path, $options);
            return json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            $this->logFailure("POST {$path}", $e);
            return null;
        }
    }

    private function delete(string $path): void
    {
        try {
            $options = [];
            if ($this->csrfToken) {
                $options['headers']['X-CSRFToken'] = $this->csrfToken;
            }

            $this->http->delete($path, $options);
        } catch (GuzzleException $e) {
            // A lesson may already be gone (404) — log at debug so it's visible
            // when chasing a problem, without turning routine deletes into noise.
            Log::debug("Kolibri DELETE {$path} failed", ['error' => $e->getMessage()]);
        }
    }

    /**
     * Log a failed Kolibri call so it never fails in silence. Records the HTTP
     * status and the exception message, but NOT the response body — bodies on the
     * auth path can contain credentials/cookies that don't belong in the log.
     */
    private function logFailure(string $op, \Throwable $e): void
    {
        $status = method_exists($e, 'getResponse') && $e->getResponse()
            ? $e->getResponse()->getStatusCode()
            : null;

        Log::warning("Kolibri {$op} failed", [
            'status' => $status,
            'error' => $e->getMessage(),
        ]);
    }
}
