<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\WordNormalizer;

final class BotService
{
    public const LEXITO_GOOGLE_SUB = 'bot:lexito';

    /**
     * @return array<string, mixed>
     */
    public static function getOrCreateLexitoUser(): array
    {
        $pdo = Database::connection();
        RoomService::ensureRoomSchemaColumns($pdo);
        $stmt = $pdo->prepare('SELECT * FROM users WHERE google_sub = ? LIMIT 1');
        $stmt->execute([self::LEXITO_GOOGLE_SUB]);
        $bot = $stmt->fetch();
        if ($bot) {
            return $bot;
        }

        $now = Database::nowUtc();
        $ins = $pdo->prepare(
            'INSERT INTO users (google_sub, display_name, avatar_color, is_guest, show_in_ranking, role, status, created_at, updated_at)
             VALUES (?, ?, ?, 0, 0, ?, ?, ?, ?)'
        );
        $ins->execute([self::LEXITO_GOOGLE_SUB, '🤖 Lexito', '#7C3AED', 'bot', 'active', $now, $now]);

        $stmt->execute([self::LEXITO_GOOGLE_SUB]);
        return $stmt->fetch() ?: [];
    }

    public static function findLexitoUserId(): ?int
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT id FROM users WHERE google_sub = ? LIMIT 1');
        $stmt->execute([self::LEXITO_GOOGLE_SUB]);
        $id = $stmt->fetchColumn();
        return $id ? (int) $id : null;
    }

    public static function matchHasBot(int $matchId): bool
    {
        $botId = self::findLexitoUserId();
        if ($botId === null) {
            return false;
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT 1 FROM match_players WHERE match_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$matchId, $botId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Calcula la cantidad objetivo de palabras, el rango de longitud y la etiqueta de nivel de Lexito.
     *
     * @return array{target: int, tier: string, label: string, min_word_len: int, max_word_len: int}
     */
    public static function computeTargetAndTier(
        int $humanUserId,
        int $durationSeconds,
        int $roundSeed,
        string $botLevel = 'auto'
    ): array {
        $u1 = (($roundSeed * 1103515245 + 12345) & 0x7fffffff) / 0x7fffffff;
        $u2 = ((($roundSeed + 7) * 1664525 + 1013904223) & 0x7fffffff) / 0x7fffffff;
        $bell = ($u1 + $u2) / 2.0; // 0..1 centrado en 0.5

        if ($botLevel === 'easy') {
            $wpm = 5.5;
            $factor = 0.75 + $bell * 0.50; // ~4 a 7 pal/min
            $tier = 'Principiante';
            $label = 'Principiante';
            $minLen = 3;
            $maxLen = 5;
        } elseif ($botLevel === 'medium') {
            $wpm = 9.0;
            $factor = 0.78 + $bell * 0.44; // ~7 a 11 pal/min
            $tier = 'Intermedio';
            $label = 'Intermedio';
            $minLen = 3;
            $maxLen = 7;
        } elseif ($botLevel === 'hard') {
            $wpm = 13.5;
            $factor = 0.82 + $bell * 0.36; // ~11 a 16 pal/min
            $tier = 'Experto';
            $label = 'Experto';
            $minLen = 4;
            $maxLen = 9;
        } else {
            // Modo Auto: adaptativo según el historial reciente del jugador
            $pdo = Database::connection();
            $stmt = $pdo->prepare(
                'SELECT rr.valid_word_count, m.round_duration_snapshot
                 FROM round_results rr
                 JOIN rounds r ON r.id = rr.round_id
                 JOIN matches m ON m.id = r.match_id
                 WHERE rr.user_id = ? AND rr.valid_word_count > 0
                 ORDER BY rr.id DESC
                 LIMIT 10'
            );
            $stmt->execute([$humanUserId]);
            $rows = $stmt->fetchAll();

            $avgWpm = 7.5;
            if ($rows) {
                $sumWpm = 0.0;
                foreach ($rows as $row) {
                    $dur = max(15, (int) $row['round_duration_snapshot']);
                    $sumWpm += ((int) $row['valid_word_count']) * (60.0 / $dur);
                }
                $avgWpm = $sumWpm / count($rows);
            }
            $wpm = max(4.0, min(18.0, $avgWpm));
            $factor = 0.78 + $bell * 0.44; // ±22%

            if ($wpm < 6.5) {
                $tier = 'Principiante';
                $minLen = 3;
                $maxLen = 5;
            } elseif ($wpm <= 10.5) {
                $tier = 'Intermedio';
                $minLen = 3;
                $maxLen = 7;
            } else {
                $tier = 'Experto';
                $minLen = 4;
                $maxLen = 9;
            }
            $label = 'Auto · ' . $tier;
        }

        $target = (int) round(($wpm * ($durationSeconds / 60.0)) * $factor);
        return [
            'target' => max(2, min(25, $target)),
            'tier' => $tier,
            'label' => $label,
            'min_word_len' => $minLen,
            'max_word_len' => $maxLen,
        ];
    }

    public static function liveProgressCount(
        int $roundId,
        int $humanUserId,
        int $durationSeconds,
        int $startedAtMs,
        int $endsAtMs,
        string $botLevel = 'auto'
    ): int {
        $info = self::computeTargetAndTier($humanUserId, $durationSeconds, $roundId, $botLevel);
        $totalMs = max(1, $endsAtMs - $startedAtMs);
        $elapsed = max(0, Database::nowMs() - $startedAtMs);
        $ratio = min(1.0, $elapsed / $totalMs);
        return (int) floor($info['target'] * $ratio);
    }

    /**
     * @param array<string, mixed> $round
     * @param array<string, mixed> $config
     */
    public static function populateRoundWordsOnClose(\PDO $pdo, array $round, array $config): void
    {
        $botId = self::findLexitoUserId();
        if ($botId === null) {
            return;
        }

        $matchId = (int) $round['match_id'];
        $mpStmt = $pdo->prepare('SELECT user_id FROM match_players WHERE match_id = ?');
        $mpStmt->execute([$matchId]);
        $playerIds = array_map('intval', $mpStmt->fetchAll(\PDO::FETCH_COLUMN));
        if (!in_array($botId, $playerIds, true)) {
            return;
        }

        $roundId = (int) $round['id'];
        $alreadyStmt = $pdo->prepare('SELECT 1 FROM words WHERE round_id = ? AND user_id = ? LIMIT 1');
        $alreadyStmt->execute([$roundId, $botId]);
        if ($alreadyStmt->fetchColumn()) {
            return;
        }

        $humanIds = array_values(array_filter($playerIds, static fn (int $id): bool => $id !== $botId));
        $humanUserId = $humanIds[0] ?? $botId;
        $durationSec = max(15, (int) ($round['round_duration_snapshot'] ?? 60));
        $roomMinLen = max(2, (int) ($round['min_word_length_snapshot'] ?? 3));
        $scoringMode = (string) ($round['scoring_mode_snapshot'] ?? 'length');
        $botLevel = (string) ($round['bot_level'] ?? 'auto');
        $diceLetters = isset($round['dice_letters']) && $round['dice_letters'] !== null
            ? (string) $round['dice_letters']
            : null;

        $info = self::computeTargetAndTier($humanUserId, $durationSec, $roundId, $botLevel);
        $picked = self::pickWordsFromDictionary(
            $info['target'],
            max($roomMinLen, $info['min_word_len']),
            max($roomMinLen, $info['max_word_len']),
            $diceLetters
        );
        if (!$picked) {
            return;
        }

        $now = Database::nowUtc();
        $ins = $pdo->prepare(
            'INSERT INTO words (round_id, user_id, original_text, normalized_text, letter_count, points_awarded, validation_status, validation_source, submitted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($picked as $word) {
            $norm = WordNormalizer::normalizeKey($word);
            $len = mb_strlen($norm, 'UTF-8');
            $pts = MatchService::calculateWordPoints($len, $scoringMode, $config);
            $ins->execute([$roundId, $botId, mb_strtoupper($word, 'UTF-8'), $norm, $len, $pts, 'valid', 'bot', $now]);
        }
    }

    /**
     * @return array<int, string>
     */
    private static function pickWordsFromDictionary(int $targetCount, int $minLen, int $maxLen, ?string $diceLetters): array
    {
        $path = DictionaryService::dictionaryPath();
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        $reservoir = [];
        $seenNorms = [];
        $eligibleCount = 0;

        while (($line = fgets($handle)) !== false) {
            $w = trim($line);
            if ($w === '') {
                continue;
            }
            $norm = WordNormalizer::normalizeKey($w);
            $len = mb_strlen($norm, 'UTF-8');
            if ($len < $minLen || $len > $maxLen || isset($seenNorms[$norm])) {
                continue;
            }
            if ($diceLetters !== null && $diceLetters !== '' && !WordNormalizer::canFormFromDice($norm, $diceLetters)) {
                continue;
            }
            $seenNorms[$norm] = true;
            $eligibleCount++;

            if (count($reservoir) < $targetCount) {
                $reservoir[] = $w;
            } else {
                $j = random_int(0, $eligibleCount - 1);
                if ($j < $targetCount) {
                    $reservoir[$j] = $w;
                }
            }
        }
        fclose($handle);

        return $reservoir;
    }
}
