<?php

namespace App\API;

use App\Entity\DailyBriefing;
use App\Repository\DailyBriefingRepository;
use FOS\RestBundle\Controller\Annotations as Rest;
use OpenApi\Attributes as OA;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[Route(path: '/briefings/daily')]
#[IsGranted('API')]
#[OA\Tag(name: 'Daily briefing')]
final class DailyBriefingController extends BaseApiController
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly EntityManagerInterface $entityManager,
    )
    {
    }

    #[Route(methods: ['GET'], path: '', name: 'daily_briefing_list')]
    #[IsGranted(new Expression("is_granted('view_other_timesheet') and is_granted('view_other_reporting')"))]
    public function list(Request $request): Response
    {
        /** @var DailyBriefingRepository $repository */
        $repository = $this->entityManager->getRepository(DailyBriefing::class);
        $limit = max(1, min(100, (int) $request->query->get('limit', 30)));
        $briefings = $repository->findRecent($limit);

        return new JsonResponse(array_map(fn (DailyBriefing $briefing): array => $this->payload($briefing, false), $briefings));
    }

    #[Route(methods: ['GET'], path: '/{date}', name: 'daily_briefing_get', requirements: ['date' => '\\d{4}-\\d{2}-\\d{2}'])]
    #[IsGranted(new Expression("is_granted('view_other_timesheet') and is_granted('view_other_reporting')"))]
    public function get(string $date): Response
    {
        /** @var DailyBriefingRepository $repository */
        $repository = $this->entityManager->getRepository(DailyBriefing::class);
        $parsedDate = $this->parseDate($date);
        if ($parsedDate === null) {
            return new JsonResponse(['message' => 'The briefing date is invalid.'], Response::HTTP_BAD_REQUEST);
        }
        $briefing = $repository->findByDate($parsedDate);
        if ($briefing === null) {
            return new JsonResponse(['message' => 'No saved briefing exists for this date.'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse($this->payload($briefing, true));
    }

    #[Route(methods: ['POST'], path: '', name: 'daily_briefing_save')]
    #[IsGranted(new Expression("is_granted('view_other_timesheet') and is_granted('view_other_reporting')"))]
    public function save(Request $request): Response
    {
        /** @var DailyBriefingRepository $repository */
        $repository = $this->entityManager->getRepository(DailyBriefing::class);
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || !is_string($payload['date'] ?? null)) {
            return new JsonResponse(['message' => 'A briefing date is required.'], Response::HTTP_BAD_REQUEST);
        }

        $date = $this->parseDate($payload['date']);
        $detailedText = $payload['detailedText'] ?? null;
        if ($date === null || !is_string($detailedText) || trim($detailedText) === '') {
            return new JsonResponse(['message' => 'A valid date and detailed briefing text are required.'], Response::HTTP_BAD_REQUEST);
        }
        if (strlen($detailedText) > 100000) {
            return new JsonResponse(['message' => 'The detailed briefing is too long to store.'], Response::HTTP_BAD_REQUEST);
        }

        $briefing = $repository->findByDate($date) ?? new DailyBriefing($date);
        $briefing->setDetailedText(trim($detailedText));
        if (array_key_exists('aiText', $payload)) {
            if ($payload['aiText'] !== null && !is_string($payload['aiText'])) {
                return new JsonResponse(['message' => 'The AI briefing must be text or null.'], Response::HTTP_BAD_REQUEST);
            }
            $briefing->setAiText($payload['aiText'] === null ? null : trim($payload['aiText']));
        }
        if (array_key_exists('aiModel', $payload)) {
            if ($payload['aiModel'] !== null && !is_string($payload['aiModel'])) {
                return new JsonResponse(['message' => 'The AI model must be text or null.'], Response::HTTP_BAD_REQUEST);
            }
            $briefing->setAiModel($payload['aiModel'] === null ? null : trim($payload['aiModel']));
        }
        if (array_key_exists('audioBase64', $payload)) {
            $audioBase64 = $payload['audioBase64'];
            if ($audioBase64 !== null && !is_string($audioBase64)) {
                return new JsonResponse(['message' => 'The audio must be a base64 string or null.'], Response::HTTP_BAD_REQUEST);
            }
            $audio = $audioBase64 === null ? null : base64_decode($audioBase64, true);
            if ($audioBase64 !== null && ($audio === false || strlen($audio) > 20 * 1024 * 1024)) {
                return new JsonResponse(['message' => 'The recording is invalid or larger than 20 MB.'], Response::HTTP_BAD_REQUEST);
            }
            $briefing->setAudioData($audio === false ? null : $audio, is_string($payload['audioMimeType'] ?? null) ? $payload['audioMimeType'] : 'audio/wav');
        }

        $this->entityManager->persist($briefing);
        $this->entityManager->flush();

        return new JsonResponse($this->payload($briefing, true), Response::HTTP_OK);
    }

    #[Route(methods: ['GET'], path: '/{date}/audio', name: 'daily_briefing_audio_saved', requirements: ['date' => '\\d{4}-\\d{2}-\\d{2}'])]
    #[IsGranted(new Expression("is_granted('view_other_timesheet') and is_granted('view_other_reporting')"))]
    public function savedAudio(string $date): Response
    {
        /** @var DailyBriefingRepository $repository */
        $repository = $this->entityManager->getRepository(DailyBriefing::class);
        $parsedDate = $this->parseDate($date);
        if ($parsedDate === null) {
            return new JsonResponse(['message' => 'The briefing date is invalid.'], Response::HTTP_BAD_REQUEST);
        }
        $briefing = $repository->findByDate($parsedDate);
        if ($briefing === null) {
            return new JsonResponse(['message' => 'No saved briefing exists for this date.'], Response::HTTP_NOT_FOUND);
        }

        $audio = $briefing->getAudioData();
        if (is_resource($audio)) {
            $audio = stream_get_contents($audio);
        }
        if (!is_string($audio) || $audio === '') {
            return new JsonResponse(['message' => 'No recording exists for this date.'], Response::HTTP_NOT_FOUND);
        }

        return new Response($audio, Response::HTTP_OK, [
            'Content-Type' => $briefing->getAudioMimeType() ?? 'audio/wav',
            'Content-Disposition' => 'inline; filename="daily-briefing-' . $date . '.wav"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Rewrites the briefing script as a detailed owner briefing with Google Gemini. Every person stays named; nothing is
     * invented. Needs GEMINI_API_KEY; GEMINI_MODEL picks the model.
     */
    #[Route(methods: ['POST'], path: '/summary', name: 'daily_briefing_summary')]
    #[IsGranted(new Expression("is_granted('view_other_timesheet') and is_granted('view_other_reporting')"))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(properties: [new OA\Property(property: 'text', type: 'string', minLength: 1, maxLength: 60000)]))]
    public function summary(Request $request): Response
    {
        $payload = json_decode($request->getContent(), true);
        $text = \is_array($payload) && \is_string($payload['text'] ?? null) ? trim($payload['text']) : '';

        if ($text === '') {
            return new JsonResponse(['message' => 'The briefing text is required.'], Response::HTTP_BAD_REQUEST);
        }
        if (\strlen($text) > 60000) {
            return new JsonResponse(['message' => 'The briefing is too long to summarise.'], Response::HTTP_BAD_REQUEST);
        }

        $apiKey = \getenv('GEMINI_API_KEY') ?: ($_ENV['GEMINI_API_KEY'] ?? '');
        if (!\is_string($apiKey) || $apiKey === '') {
            return new JsonResponse(['message' => 'Summaries are not configured. Add GEMINI_API_KEY to the backend environment.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $model = \getenv('GEMINI_MODEL') ?: 'gemini-2.5-flash';
        if (!preg_match('/^[a-zA-Z0-9.\-]+$/', $model)) {
            return new JsonResponse(['message' => 'GEMINI_MODEL is not a valid model name.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $instructions = 'You turn a daily timesheet report into a detailed, professional briefing for company owners and managers. '
            . 'This is not a short summary: preserve the operational detail from the report. '
            . 'Start with one owner-overview paragraph covering total recorded time, employee coverage, employees with no time, running timers, late entries and top work areas when present. '
            . 'Then write one separate paragraph for every employee, in the same order as the report. Never combine employees, omit an employee, or replace employee updates with a count. '
            . 'Each employee paragraph must include the person\'s name, total time, projects, activities, durations, useful descriptions, running timers and late entries when present. Explicitly say when an employee recorded no time. '
            . 'Use plain English sentences suitable for reading aloud. Do not use markdown, bullet lists, tables or emoji. Keep a blank line between the owner overview and each employee paragraph. '
            . 'Use only facts from the report: never invent work, times, priorities or names. Keep durations as written. Say dates the way people speak them, e.g. April 3rd, 2026, never as numbers like 03/04/2026.';

        $response = $this->httpClient->request('POST', 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', [
            'headers' => ['x-goog-api-key' => $apiKey],
            'json' => [
                'systemInstruction' => ['parts' => [['text' => $instructions]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $text]]]],
                'generationConfig' => ['temperature' => 0.2, 'maxOutputTokens' => 4096],
            ],
            'timeout' => 120,
        ]);

        if ($response->getStatusCode() >= 400) {
            // Gemini's own reason (e.g. a wrong key or model name) helps whoever configures it
            $reason = $response->toArray(false)['error']['message'] ?? null;

            return new JsonResponse(['message' => 'Gemini could not create the summary' . (\is_string($reason) ? ': ' . $reason : '.')], Response::HTTP_BAD_GATEWAY);
        }
        $data = $response->toArray(false);
        $summary = trim(implode('', array_map(
            fn ($part) => \is_array($part) && \is_string($part['text'] ?? null) ? $part['text'] : '',
            $data['candidates'][0]['content']['parts'] ?? []
        )));
        if ($summary === '') {
            return new JsonResponse(['message' => 'Gemini returned no summary.'], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse(['summary' => $summary, 'model' => $model]);
    }

    #[Route(methods: ['POST'], path: '/audio', name: 'daily_briefing_audio')]
    #[IsGranted(new Expression("is_granted('view_other_timesheet') and is_granted('view_other_reporting')"))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(properties: [new OA\Property(property: 'text', type: 'string', minLength: 1, maxLength: 12000)]))]
    public function audio(Request $request): Response
    {
        // A detailed owner briefing can take longer than PHP's normal request limit to synthesize.
        set_time_limit(300);
        $payload = json_decode($request->getContent(), true);
        $text = \is_array($payload) && \is_string($payload['text'] ?? null) ? trim($payload['text']) : '';

        if ($text === '') {
            return new JsonResponse(['message' => 'The briefing text is required.'], Response::HTTP_BAD_REQUEST);
        }
        if (\strlen($text) > 12000) {
            return new JsonResponse(['message' => 'The briefing is too long to convert to audio.'], Response::HTTP_BAD_REQUEST);
        }

        $apiKey = \getenv('GEMINI_API_KEY') ?: ($_ENV['GEMINI_API_KEY'] ?? '');
        if (!\is_string($apiKey) || $apiKey === '') {
            return new JsonResponse(['message' => 'Audio download is not configured. Add GEMINI_API_KEY to the backend environment.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $model = \getenv('GEMINI_TTS_MODEL') ?: 'gemini-2.5-flash-preview-tts';
        $voice = \getenv('GEMINI_TTS_VOICE') ?: 'Kore';
        if (!preg_match('/^[a-zA-Z0-9.\-]+$/', $model) || !preg_match('/^[a-zA-Z]+$/', $voice)) {
            return new JsonResponse(['message' => 'GEMINI_TTS_MODEL or GEMINI_TTS_VOICE is not valid.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        // Google Gemini text-to-speech: answers with raw 16-bit PCM, which is wrapped in a WAV header below
        try {
            $response = $this->httpClient->request('POST', 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', [
                'headers' => ['x-goog-api-key' => $apiKey],
                'json' => [
                    'contents' => [['parts' => [['text' => 'Read this daily briefing aloud in a calm, clear, professional voice: ' . $text]]]],
                    'generationConfig' => [
                        'responseModalities' => ['AUDIO'],
                        'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]]],
                    ],
                ],
                'timeout' => 300,
            ]);
        } catch (TransportExceptionInterface) {
            return new JsonResponse(['message' => 'Audio generation timed out. Use Play aloud for immediate browser playback, then try Create recording again later.'], Response::HTTP_GATEWAY_TIMEOUT);
        }

        if ($response->getStatusCode() >= 400) {
            $reason = $response->toArray(false)['error']['message'] ?? null;

            return new JsonResponse(['message' => 'Gemini could not create the audio' . (\is_string($reason) ? ': ' . $reason : '.')], Response::HTTP_BAD_GATEWAY);
        }
        $inline = $response->toArray(false)['candidates'][0]['content']['parts'][0]['inlineData'] ?? null;
        $pcm = \is_array($inline) && \is_string($inline['data'] ?? null) ? base64_decode($inline['data'], true) : false;
        if ($pcm === false || $pcm === '') {
            return new JsonResponse(['message' => 'Gemini returned no audio.'], Response::HTTP_BAD_GATEWAY);
        }
        // e.g. "audio/L16;codec=pcm;rate=24000"
        $rate = preg_match('/rate=(\d+)/', (string) ($inline['mimeType'] ?? ''), $m) ? (int) $m[1] : 24000;

        return new Response($this->wav($pcm, $rate), Response::HTTP_OK, [
            'Content-Type' => 'audio/wav',
            'Content-Disposition' => 'inline; filename="daily-briefing.wav"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** 16-bit mono PCM as a WAV file. */
    private function wav(string $pcm, int $rate): string
    {
        $channels = 1;
        $bits = 16;
        $byteRate = $rate * $channels * $bits / 8;

        return 'RIFF' . pack('V', 36 + \strlen($pcm)) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, $channels, $rate, $byteRate, $channels * $bits / 8, $bits)
            . 'data' . pack('V', \strlen($pcm)) . $pcm;
    }

    private function parseDate(string $date): ?DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date ? $parsed : null;
    }

    /** @return array<string, mixed> */
    private function payload(DailyBriefing $briefing, bool $includeText): array
    {
        $payload = [
            'id' => $briefing->getId(),
            'date' => $briefing->getBriefingDate()->format('Y-m-d'),
            'updatedAt' => $briefing->getUpdatedAt()->format(DATE_ATOM),
            'hasAudio' => $briefing->getAudioData() !== null,
            'aiModel' => $briefing->getAiModel(),
        ];
        if ($includeText) {
            $payload['detailedText'] = $briefing->getDetailedText();
            $payload['aiText'] = $briefing->getAiText();
        }

        return $payload;
    }
}
