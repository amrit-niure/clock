<?php

namespace App\API;

use FOS\RestBundle\Controller\Annotations as Rest;
use OpenApi\Attributes as OA;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[Route(path: '/briefings/daily')]
#[IsGranted('API')]
#[OA\Tag(name: 'Daily briefing')]
final class DailyBriefingController extends BaseApiController
{
    public function __construct(private readonly HttpClientInterface $httpClient)
    {
    }

    /**
     * Rewrites the briefing script as a natural spoken summary with Google Gemini. Every person stays named; nothing is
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

        $instructions = 'You turn a daily timesheet report into a short spoken briefing for a manager. '
            . 'Write plain English sentences meant to be read aloud: no headings, lists, markdown or emoji. '
            . 'Name every person in the report individually, in the same order; never replace people with counts. '
            . 'For each person give their total time and what they worked on, merging similar descriptions. '
            . 'Mention timers still running and late entries. Say who recorded no time. '
            . 'Use only facts from the report: never invent work, times or names. Keep durations as written. Say dates the way people speak them, e.g. April 3rd, 2026, never as numbers like 03/04/2026.';

        $response = $this->httpClient->request('POST', 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', [
            'headers' => ['x-goog-api-key' => $apiKey],
            'json' => [
                'systemInstruction' => ['parts' => [['text' => $instructions]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $text]]]],
                'generationConfig' => ['temperature' => 0.3],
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
        $response = $this->httpClient->request('POST', 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', [
            'headers' => ['x-goog-api-key' => $apiKey],
            'json' => [
                'contents' => [['parts' => [['text' => 'Read this daily briefing aloud in a calm, clear, professional voice: ' . $text]]]],
                'generationConfig' => [
                    'responseModalities' => ['AUDIO'],
                    'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]]],
                ],
            ],
            'timeout' => 180,
        ]);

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
            'Content-Disposition' => 'attachment; filename="daily-briefing.wav"',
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
}
