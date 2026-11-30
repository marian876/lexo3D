<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use RuntimeException;

final class RoomService
{
    private const CODE_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $input
     */
    public static function createRoom(int $hostUserId, array $input, array $config): array
    {
        $roomCfg = $config['room'];
        $name = trim(strip_tags((string) ($input['name'] ?? '')));
        if ($name === '') {
            $name = 'Sala LEXO';
        }
        $name = mb_substr($name, 0, 50, 'UTF-8');

        $isPractice = !empty($input['is_practice']);
        $maxPlayers = $isPractice ? 1 : (int) ($input['max_players'] ?? $roomCfg['default_max_players']);
        if (!$isPractice && !in_array($maxPlayers, $roomCfg['max_players_options'], true)) {
            $maxPlayers = (int) $roomCfg['default_max_players'];
        }

        $roundCount = (int) ($input['round_count'] ?? $roomCfg['default_round_count']);
        if (!in_array($roundCount, $roomCfg['round_counts'], true)) {
            $roundCount = (int) $roomCfg['default_round_count'];
        }

        $roundDuration = (int) ($input['round_duration_seconds'] ?? $roomCfg['default_round_duration']);
        if (!in_array($roundDuration, $roomCfg['round_durations'], true)) {
            $roundDuration = (int) $roomCfg['default_round_duration'];
        }

        $scoringMode = (string) ($input['scoring_mode'] ?? $roomCfg['default_scoring_mode']);
        if (!array_key_exists($scoringMode, $roomCfg['scoring_modes'])) {
            $scoringMode = (string) $roomCfg['default_scoring_mode'];
        }

        $validationMode = (string) ($input['validation_mode'] ?? $roomCfg['default_validation_mode']);
        if (!array_key_exists($validationMode, $roomCfg['validation_modes'])) {
            $validationMode = (string) $roomCfg['default_validation_mode'];
        }

        $minLength = (int) ($input['min_word_length'] ?? $roomCfg['default_min_word_length']);
        if (!in_array($minLength, $roomCfg['min_word_lengths'], true)) {
            $minLength = (int) $roomCfg['default_min_word_length'];
        }

        $soundEnabled = ((string) ($input['sound_enabled'] ?? '1')) === '0' ? 0 : 1;
        $rawDiceControl = (string) ($input['dice_control_enabled'] ?? '0');
        $diceControlEnabled = in_array($rawDiceControl, ['1', '2'], true) ? 1 : 0;
        $showDiceLetters = ($diceControlEnabled === 1 && ($rawDiceControl === '2' || ((string) ($input['show_dice_letters'] ?? '0')) === '1')) ? 1 : 0;
        $uniqueWordsMode = (!$isPractice && ((string) ($input['unique_words_mode'] ?? '0')) === '1') ? 1 : 0;
        $remotePhotoMode = (!$isPractice && ((string) ($input['remote_photo_mode'] ?? '0')) === '1') ? 1 : 0;
        $rawBotLevel = (string) ($input['bot_level'] ?? '');
        $botLevel = in_array($rawBotLevel, ['auto', 'easy', 'medium', 'hard'], true) ? $rawBotLevel : null;
        $rawTheme = trim(strip_tags((string) ($input['theme_topic'] ?? '')));
        $themeTopic = $rawTheme !== '' ? mb_substr($rawTheme, 0, 45, 'UTF-8') : null;

        $pdo = Database::connection();
        self::ensureRoomSchemaColumns($pdo);
        $code = self::generateUniqueCode($roomCfg['code_prefix']);
        $now = Database::nowUtc();

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO rooms (code, name, host_user_id, status, max_players, round_count, round_duration_seconds, scoring_mode, validation_mode, min_word_length, sound_enabled, dice_control_enabled, show_dice_letters, unique_words_mode, remote_photo_mode, bot_level, theme_topic, language, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $code,
                $name,
                $hostUserId,
                'waiting',
                $maxPlayers,
                $roundCount,
                $roundDuration,
                $scoringMode,
                $validationMode,
                $minLength,
                $soundEnabled,
                $diceControlEnabled,
                $showDiceLetters,
                $uniqueWordsMode,
                $remotePhotoMode,
                $botLevel,
                $themeTopic,
                'es',
                $now,
            ]);
            $roomId = (int) $pdo->lastInsertId();

            $rp = $pdo->prepare(
                'INSERT INTO room_players (room_id, user_id, status, is_host, is_ready, connection_state, last_seen_at, joined_at)
                 VALUES (?, ?, ?, 1, 1, ?, ?, ?)'
            );
            $rp->execute([$roomId, $hostUserId, 'active', 'online', $now, $now]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::findByCode($code) ?? [];
    }

    public static function normalizeCode(string $raw): string
    {
        $clean = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $raw) ?? '');
        if ($clean === '') {
            return '';
        }
        if (str_starts_with($clean, 'LEX') && strlen($clean) > 3) {
            return $clean;
        }
        if (strlen($clean) === 4) {
            return 'LEX' . $clean;
        }
        return $clean;
    }

    public static function findByCode(string $rawCode): ?array
    {
        $code = self::normalizeCode($rawCode);
        if ($code === '') {
            return null;
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            "SELECT r.*, u.display_name AS host_name
             FROM rooms r
             JOIN users u ON u.id = r.host_user_id
             WHERE r.code = ? OR REPLACE(r.code, '-', '') = ? LIMIT 1"
        );
        $stmt->execute([$code, $code]);
        $room = $stmt->fetch();
        return $room ?: null;
    }

    public static function joinRoom(int $userId, string $rawCode): array
    {
        $room = self::findByCode($rawCode);
        if (!$room) {
            throw new RuntimeException('No encontramos ninguna sala con ese código.');
        }

        if ($room['status'] === 'closed') {
            throw new RuntimeException('Esta sala fue cerrada por el anfitrión.');
        }

        if ((int) $room['max_players'] === 1 && (int) $room['host_user_id'] !== $userId) {
            throw new RuntimeException('Esta partida es un modo práctica individual.');
        }

        $pdo = Database::connection();
        $now = Database::nowUtc();

        $existingStmt = $pdo->prepare('SELECT * FROM room_players WHERE room_id = ? AND user_id = ? LIMIT 1');
        $existingStmt->execute([$room['id'], $userId]);
        $existing = $existingStmt->fetch();

        if ($existing) {
            if ($existing['status'] === 'active') {
                $upd = $pdo->prepare('UPDATE room_players SET connection_state = ?, last_seen_at = ? WHERE id = ?');
                $upd->execute(['online', $now, $existing['id']]);
                return $room;
            }
            if ($room['status'] !== 'waiting') {
                throw new RuntimeException('La partida ya comenzó y abandonaste la sala.');
            }
        }

        if ($room['status'] !== 'waiting') {
            throw new RuntimeException('Esta partida ya comenzó. Pedile al anfitrión una revancha al terminar.');
        }

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM room_players WHERE room_id = ? AND status = ?');
        $countStmt->execute([$room['id'], 'active']);
        $activeCount = (int) $countStmt->fetchColumn();
        if ($activeCount >= (int) $room['max_players']) {
            throw new RuntimeException('La sala ya alcanzó el máximo de jugadores.');
        }

        if ($existing) {
            $upd = $pdo->prepare(
                'UPDATE room_players SET status = ?, is_ready = 1, connection_state = ?, last_seen_at = ?, joined_at = ?, left_at = NULL WHERE id = ?'
            );
            $upd->execute(['active', 'online', $now, $now, $existing['id']]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO room_players (room_id, user_id, status, is_host, is_ready, connection_state, last_seen_at, joined_at)
                 VALUES (?, ?, ?, 0, 1, ?, ?, ?)'
            );
            $ins->execute([$room['id'], $userId, 'active', 'online', $now, $now]);
        }

        return $room;
    }

    public static function touchPresence(int $roomId, int $userId): void
    {
        $pdo = Database::connection();
        $now = Database::nowUtc();
        $upd = $pdo->prepare(
            'UPDATE room_players SET connection_state = ?, last_seen_at = ? WHERE room_id = ? AND user_id = ? AND status = ?'
        );
        $upd->execute(['online', $now, $roomId, $userId, 'active']);

        // Marcar offline a quienes llevan > 20 segundos sin pulso (sin expulsarlos)
        $cutoff = gmdate('Y-m-d H:i:s', time() - 20);
        $off = $pdo->prepare(
            'UPDATE room_players SET connection_state = ? WHERE room_id = ? AND status = ? AND last_seen_at < ?'
        );
        $off->execute(['offline', $roomId, 'active', $cutoff]);
    }

    public static function isMember(int $roomId, int $userId): bool
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT 1 FROM room_players WHERE room_id = ? AND user_id = ? AND status = ? LIMIT 1');
        $stmt->execute([$roomId, $userId, 'active']);
        return (bool) $stmt->fetchColumn();
    }

    public static function getPlayers(int $roomId): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            'SELECT rp.user_id, rp.is_host, rp.is_ready, rp.connection_state, rp.last_seen_at,
                    u.display_name, u.avatar_url, u.avatar_color, u.is_guest,
                    COALESCE(ps.experience_total, 0) AS experience_total,
                    COALESCE(ps.stars_total, 0) AS stars_total
             FROM room_players rp
             JOIN users u ON u.id = rp.user_id
             LEFT JOIN player_stats ps ON ps.user_id = rp.user_id
             WHERE rp.room_id = ? AND rp.status = ?
             ORDER BY rp.is_host DESC, rp.joined_at ASC'
        );
        $stmt->execute([$roomId, 'active']);
        return $stmt->fetchAll();
    }

    public static function leaveRoom(int $roomId, int $userId): void
    {
        $pdo = Database::connection();
        $now = Database::nowUtc();
        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare(
                'UPDATE room_players SET status = ?, connection_state = ?, left_at = ? WHERE room_id = ? AND user_id = ?'
            );
            $upd->execute(['left', 'offline', $now, $roomId, $userId]);

            $roomStmt = $pdo->prepare('SELECT * FROM rooms WHERE id = ? LIMIT 1');
            $roomStmt->execute([$roomId]);
            $room = $roomStmt->fetch();

            if ($room && (int) $room['host_user_id'] === $userId) {
                $nextStmt = $pdo->prepare(
                    'SELECT user_id FROM room_players WHERE room_id = ? AND status = ? ORDER BY joined_at ASC LIMIT 1'
                );
                $nextStmt->execute([$roomId, 'active']);
                $nextHost = $nextStmt->fetchColumn();

                if ($nextHost) {
                    $pdo->prepare('UPDATE rooms SET host_user_id = ? WHERE id = ?')->execute([(int) $nextHost, $roomId]);
                    $pdo->prepare('UPDATE room_players SET is_host = 1 WHERE room_id = ? AND user_id = ?')->execute([$roomId, (int) $nextHost]);
                } elseif ($room['status'] === 'waiting') {
                    $pdo->prepare('UPDATE rooms SET status = ?, finished_at = ? WHERE id = ?')->execute(['closed', $now, $roomId]);
                }
            }
            $pdo->commit();

            $activeStmt = $pdo->prepare('SELECT COUNT(*) FROM room_players WHERE room_id = ? AND status = ?');
            $activeStmt->execute([$roomId, 'active']);
            if ((int) $activeStmt->fetchColumn() === 0) {
                MatchService::deleteRoomPhotos($roomId);
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Snapshot unificado de la sala + partida + ronda activa para polling y vistas.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function getFullState(string $code, int $viewerUserId, array $config): array
    {
        $room = self::findByCode($code);
        if (!$room) {
            throw new RuntimeException('Sala no encontrada.');
        }

        self::touchPresence((int) $room['id'], $viewerUserId);
        $players = self::getPlayers((int) $room['id']);

        $match = MatchService::getLatestMatchForRoom((int) $room['id']);
        $round = null;
        $myWords = [];
        $roundResults = [];
        $matchStandings = [];
        $matchRoundsWords = [];
        $newAchievements = [];

        if ($match) {
            $round = MatchService::getLatestRoundForMatch((int) $match['id']);
            if ($round && $round['status'] === 'active') {
                // Cierre automático autorizado por el reloj del servidor
                if (Database::nowMs() >= (int) $round['ends_at_ms']) {
                    MatchService::closeRound((int) $round['id'], $config);
                    $round = MatchService::getRoundById((int) $round['id']);
                    $match = MatchService::getMatchById((int) $match['id']);
                }
            }

            if ($round) {
                $myWords = MatchService::getPlayerRoundWords((int) $round['id'], $viewerUserId);
                $round['has_dice_control'] = !empty($round['dice_letters']);
                $round['dice_photo_url'] = !empty($round['dice_photo_path'])
                    ? ('/api/round/photo?round_id=' . (int) $round['id'] . '&v=' . substr(md5((string) $round['dice_photo_path']), 0, 8))
                    : null;
                unset($round['dice_photo_path']);
                if (BotService::matchHasBot((int) $match['id'])) {
                    $botLevel = (string) ($room['bot_level'] ?? 'auto');
                    $botInfo = BotService::computeTargetAndTier(
                        $viewerUserId,
                        (int) $match['round_duration_snapshot'],
                        (int) $round['id'],
                        $botLevel
                    );
                    $round['lexito_level_label'] = $botInfo['label'];
                    if ($round['status'] === 'active') {
                        $round['lexito_live_words'] = BotService::liveProgressCount(
                            (int) $round['id'],
                            $viewerUserId,
                            (int) $match['round_duration_snapshot'],
                            (int) $round['started_at_ms'],
                            (int) $round['ends_at_ms'],
                            $botLevel
                        );
                    }
                }
                $showLettersOnScreen = (int) ($match['show_dice_letters_snapshot'] ?? $room['show_dice_letters'] ?? 0) === 1;
                if ($round['status'] === 'active') {
                    if (!$showLettersOnScreen) {
                        // Nunca exponer las letras de los dados en pantalla durante la ronda activa salvo que la sala lo habilite
                        unset($round['dice_letters']);
                    }
                } else {
                    $roundResults = MatchService::getRoundResultsWithWords((int) $round['id']);
                }
            }

            $matchStandings = MatchService::getMatchStandings((int) $match['id']);
            if ($match['status'] === 'finished') {
                $matchRoundsWords = MatchService::getMatchAllRoundWords((int) $match['id']);
                $newAchievements = StatsService::getMatchUnlockedAchievements((int) $match['id'], $viewerUserId);
            }
        }

        // Refrescar estado de sala si la partida cerró
        $room = self::findByCode($code) ?? $room;

        return [
            'server_now_ms' => Database::nowMs(),
            'room' => $room,
            'players' => $players,
            'is_host' => (int) $room['host_user_id'] === $viewerUserId,
            'match' => $match,
            'round' => $round,
            'my_words' => $myWords,
            'round_results' => $roundResults,
            'match_standings' => $matchStandings,
            'match_rounds_words' => $matchRoundsWords,
            'unlocked_achievements' => $newAchievements,
        ];
    }

    private static function generateUniqueCode(string $prefix): string
    {
        $pdo = Database::connection();
        $alphabetLen = strlen(self::CODE_ALPHABET);

        for ($attempt = 0; $attempt < 15; $attempt++) {
            $suffix = '';
            for ($i = 0; $i < 4; $i++) {
                $suffix .= self::CODE_ALPHABET[random_int(0, $alphabetLen - 1)];
            }
            $code = $prefix . $suffix;

            $stmt = $pdo->prepare('SELECT 1 FROM rooms WHERE code = ? LIMIT 1');
            $stmt->execute([$code]);
            if (!$stmt->fetchColumn()) {
                return $code;
            }
        }

        throw new RuntimeException('No se pudo generar un código de sala único.');
    }

    public static function ensureRoomSchemaColumns(\PDO $pdo): void
    {
        $isMysql = Database::driver() === 'mysql';
        $migrations = [
            ['users', 'show_in_ranking', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 1' : 'INTEGER NOT NULL DEFAULT 1'],
            ['users', 'profile_public', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 1' : 'INTEGER NOT NULL DEFAULT 1'],
            ['rooms', 'sound_enabled', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 1' : 'INTEGER NOT NULL DEFAULT 1'],
            ['rooms', 'dice_control_enabled', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['rooms', 'show_dice_letters', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['rooms', 'unique_words_mode', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['rooms', 'remote_photo_mode', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['rooms', 'bot_level', $isMysql ? 'VARCHAR(24) NULL' : 'TEXT NULL'],
            ['rooms', 'theme_topic', $isMysql ? 'VARCHAR(60) NULL' : 'TEXT NULL'],
            ['matches', 'dice_control_snapshot', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['matches', 'show_dice_letters_snapshot', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['matches', 'unique_words_snapshot', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['matches', 'remote_photo_snapshot', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
            ['matches', 'theme_topic_snapshot', $isMysql ? 'VARCHAR(60) NULL' : 'TEXT NULL'],
            ['rounds', 'dice_letters', $isMysql ? 'VARCHAR(40) NULL' : 'TEXT NULL'],
            ['rounds', 'dice_photo_path', $isMysql ? 'VARCHAR(255) NULL' : 'TEXT NULL'],
        ];
        foreach ($migrations as [$table, $col, $def]) {
            try {
                $pdo->query("SELECT {$col} FROM {$table} LIMIT 1");
            } catch (\Throwable $e) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$def}");
            }
        }

        if ($isMysql) {
            self::ensureMysqlEnumIncludes($pdo, 'users', 'role', 'bot', "ENUM('player', 'admin', 'bot') NOT NULL DEFAULT 'player'");
            self::ensureMysqlEnumIncludes($pdo, 'words', 'validation_source', 'bot', "ENUM('table', 'dictionary', 'format', 'bot') NOT NULL DEFAULT 'table'");
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS word_rejections (
                  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                  word_id INT UNSIGNED NOT NULL,
                  user_id INT UNSIGNED NOT NULL,
                  created_at DATETIME NOT NULL,
                  UNIQUE KEY uq_word_reject_user (word_id, user_id),
                  CONSTRAINT fk_word_rejections_word FOREIGN KEY (word_id) REFERENCES words(id) ON DELETE CASCADE,
                  CONSTRAINT fk_word_rejections_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS room_invitations (
                  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                  room_id INT UNSIGNED NOT NULL,
                  from_user_id INT UNSIGNED NOT NULL,
                  to_user_id INT UNSIGNED NOT NULL,
                  status ENUM('pending', 'accepted', 'declined') NOT NULL DEFAULT 'pending',
                  created_at DATETIME NOT NULL,
                  KEY idx_room_inv_to_status (to_user_id, status),
                  CONSTRAINT fk_room_inv_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE,
                  CONSTRAINT fk_room_inv_from FOREIGN KEY (from_user_id) REFERENCES users(id) ON DELETE CASCADE,
                  CONSTRAINT fk_room_inv_to FOREIGN KEY (to_user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } else {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS word_rejections (
                  id INTEGER PRIMARY KEY AUTOINCREMENT,
                  word_id INTEGER NOT NULL REFERENCES words(id) ON DELETE CASCADE,
                  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                  created_at TEXT NOT NULL,
                  UNIQUE (word_id, user_id)
                )'
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS room_invitations (
                  id INTEGER PRIMARY KEY AUTOINCREMENT,
                  room_id INTEGER NOT NULL REFERENCES rooms(id) ON DELETE CASCADE,
                  from_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                  to_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                  status TEXT NOT NULL DEFAULT 'pending',
                  created_at TEXT NOT NULL
                )"
            );
        }
    }

    /**
     * Asegura que una columna ENUM en MySQL incluya un valor requerido en bases ya creadas.
     */
    private static function ensureMysqlEnumIncludes(
        \PDO $pdo,
        string $table,
        string $column,
        string $value,
        string $definition
    ): void {
        $stmt = $pdo->prepare(
            'SELECT COLUMN_TYPE
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
             LIMIT 1'
        );
        $stmt->execute([$table, $column]);
        $columnType = (string) ($stmt->fetchColumn() ?: '');
        if ($columnType !== '' && !str_contains($columnType, "'{$value}'")) {
            $pdo->exec("ALTER TABLE {$table} MODIFY COLUMN {$column} {$definition}");
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function searchInvitableUsers(int $excludeUserId, string $query = ''): array
    {
        $pdo = Database::connection();
        self::ensureRoomSchemaColumns($pdo);
        $q = trim($query);
        if ($q !== '') {
            $stmt = $pdo->prepare(
                "SELECT id, display_name, avatar_url, avatar_color, is_guest
                 FROM users
                 WHERE id != ? AND status = ? AND profile_public = 1 AND (google_sub IS NULL OR google_sub != 'bot:lexito') AND LOWER(display_name) LIKE LOWER(?)
                 ORDER BY is_guest ASC, id DESC
                 LIMIT 20"
            );
            $stmt->execute([$excludeUserId, 'active', '%' . $q . '%']);
        } else {
            $stmt = $pdo->prepare(
                "SELECT id, display_name, avatar_url, avatar_color, is_guest
                 FROM users
                 WHERE id != ? AND status = ? AND profile_public = 1 AND (google_sub IS NULL OR google_sub != 'bot:lexito')
                 ORDER BY is_guest ASC, id DESC
                 LIMIT 20"
            );
            $stmt->execute([$excludeUserId, 'active']);
        }
        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>
     */
    public static function sendInvitation(int $roomId, int $fromUserId, string $target): array
    {
        $pdo = Database::connection();
        self::ensureRoomSchemaColumns($pdo);

        $rStmt = $pdo->prepare('SELECT * FROM rooms WHERE id = ? LIMIT 1');
        $rStmt->execute([$roomId]);
        $room = $rStmt->fetch();
        if (!$room || $room['status'] !== 'waiting') {
            throw new RuntimeException('La sala ya no está esperando jugadores.');
        }

        $targetClean = trim($target);
        if ($targetClean === '') {
            throw new RuntimeException('Escribí o elegí el apodo de la persona a invitar.');
        }

        if (ctype_digit($targetClean)) {
            $uStmt = $pdo->prepare('SELECT id, display_name FROM users WHERE id = ? AND id != ? LIMIT 1');
            $uStmt->execute([(int) $targetClean, $fromUserId]);
        } else {
            $uStmt = $pdo->prepare(
                'SELECT id, display_name FROM users
                 WHERE LOWER(display_name) = LOWER(?) AND id != ?
                 ORDER BY is_guest ASC, id DESC LIMIT 1'
            );
            $uStmt->execute([$targetClean, $fromUserId]);
        }
        $toUser = $uStmt->fetch();
        if (!$toUser) {
            throw new RuntimeException("No encontramos a nadie con el apodo \"{$targetClean}\" en la app.");
        }

        $toUserId = (int) $toUser['id'];
        $now = Database::nowUtc();

        // Evitar duplicados pendientes en la misma sala
        $dupStmt = $pdo->prepare(
            'SELECT id FROM room_invitations WHERE room_id = ? AND to_user_id = ? AND status = ? LIMIT 1'
        );
        $dupStmt->execute([$roomId, $toUserId, 'pending']);
        $existingId = $dupStmt->fetchColumn();
        if ($existingId) {
            $pdo->prepare('UPDATE room_invitations SET created_at = ?, from_user_id = ? WHERE id = ?')
                ->execute([$now, $fromUserId, (int) $existingId]);
            return ['id' => (int) $existingId, 'to_display_name' => (string) $toUser['display_name']];
        }

        $ins = $pdo->prepare(
            'INSERT INTO room_invitations (room_id, from_user_id, to_user_id, status, created_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $ins->execute([$roomId, $fromUserId, $toUserId, 'pending', $now]);

        return [
            'id' => (int) $pdo->lastInsertId(),
            'to_user_id' => $toUserId,
            'to_display_name' => (string) $toUser['display_name'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getPendingInvitations(int $userId): array
    {
        $pdo = Database::connection();
        self::ensureRoomSchemaColumns($pdo);

        $stmt = $pdo->prepare(
            "SELECT ri.id, ri.room_id, ri.created_at,
                    r.code AS room_code, r.name AS room_name, r.round_count, r.round_duration_seconds,
                    u.display_name AS from_name, u.avatar_url AS from_avatar_url, u.avatar_color AS from_avatar_color
             FROM room_invitations ri
             JOIN rooms r ON r.id = ri.room_id
             JOIN users u ON u.id = ri.from_user_id
             WHERE ri.to_user_id = ? AND ri.status = 'pending' AND r.status = 'waiting'
             ORDER BY ri.id DESC
             LIMIT 3"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    public static function respondInvitation(int $invitationId, int $userId, string $action): ?string
    {
        $pdo = Database::connection();
        self::ensureRoomSchemaColumns($pdo);

        $stmt = $pdo->prepare(
            'SELECT ri.*, r.code AS room_code, r.status AS room_status
             FROM room_invitations ri
             JOIN rooms r ON r.id = ri.room_id
             WHERE ri.id = ? AND ri.to_user_id = ? LIMIT 1'
        );
        $stmt->execute([$invitationId, $userId]);
        $inv = $stmt->fetch();
        if (!$inv) {
            throw new RuntimeException('Invitación no encontrada.');
        }

        $newStatus = $action === 'accept' ? 'accepted' : 'declined';
        $pdo->prepare('UPDATE room_invitations SET status = ? WHERE id = ?')
            ->execute([$newStatus, $invitationId]);

        if ($newStatus === 'accepted') {
            if ($inv['room_status'] !== 'waiting') {
                throw new RuntimeException('La partida de esta sala ya comenzó o finalizó.');
            }
            self::joinRoom($userId, (string) $inv['room_code']);
            return (string) $inv['room_code'];
        }

        return null;
    }
}
