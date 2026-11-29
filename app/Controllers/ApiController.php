<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\AuthService;
use App\Services\MatchService;
use App\Services\RoomService;
use App\Services\StatsService;
use App\Support\Response;
use App\Support\Session;

final class ApiController
{
    /**
     * @param array<string, mixed> $config
     */
    public static function roomState(array $config): never
    {
        $user = AuthService::currentUser();
        if (!$user) {
            Response::json(['ok' => false, 'error' => 'Sesión no iniciada.'], 401);
        }

        $code = (string) ($_GET['code'] ?? '');
        if ($code === '') {
            Response::json(['ok' => false, 'error' => 'Falta el código de sala.'], 400);
        }

        try {
            $state = RoomService::getFullState($code, (int) $user['id'], $config);
            Response::json(['ok' => true, 'data' => $state]);
        } catch (\Throwable $e) {
            Response::json(['ok' => false, 'error' => $e->getMessage()], 404);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function startMatch(array $config): never
    {
        $user = self::requireAuthJson();
        self::requireCsrfJson();
        $body = self::jsonBody();
        $photoPath = null;

        try {
            $room = RoomService::findByCode((string) ($body['code'] ?? ''));
            if (!$room) {
                Response::json(['ok' => false, 'error' => 'Sala no encontrada.'], 404);
            }
            $photoPath = self::saveUploadedDicePhoto();
            $match = MatchService::startMatch(
                (int) $room['id'],
                (int) $user['id'],
                $config,
                (string) ($body['dice_letters'] ?? ''),
                $photoPath
            );
            Response::json(['ok' => true, 'match' => $match]);
        } catch (\Throwable $e) {
            if ($photoPath !== null) {
                $full = dirname(__DIR__, 2) . '/storage/uploads/rounds/' . basename($photoPath);
                if (is_file($full)) {
                    @unlink($full);
                }
            }
            Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function submitWord(array $config): never
    {
        $user = self::requireAuthJson();
        self::requireCsrfJson();
        $body = self::jsonBody();

        $roundId = (int) ($body['round_id'] ?? 0);
        $word = (string) ($body['word'] ?? '');
        if ($roundId <= 0) {
            Response::json(['ok' => false, 'error' => 'Ronda inválida.'], 400);
        }

        try {
            $saved = MatchService::submitWord($roundId, (int) $user['id'], $word, $config);
            Response::json(['ok' => true, 'word' => $saved]);
        } catch (\Throwable $e) {
            Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public static function nextRound(): never
    {
        $user = self::requireAuthJson();
        self::requireCsrfJson();
        $body = self::jsonBody();

        $matchId = (int) ($body['match_id'] ?? 0);
        $photoPath = null;
        try {
            $photoPath = self::saveUploadedDicePhoto();
            $round = MatchService::startNextRound(
                $matchId,
                (int) $user['id'],
                (string) ($body['dice_letters'] ?? ''),
                $photoPath
            );
            Response::json(['ok' => true, 'round' => $round]);
        } catch (\Throwable $e) {
            if ($photoPath !== null) {
                $full = dirname(__DIR__, 2) . '/storage/uploads/rounds/' . basename($photoPath);
                if (is_file($full)) {
                    @unlink($full);
                }
            }
            Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public static function matchDetail(): never
    {
        $user = self::requireAuthJson();
        $matchId = (int) ($_GET['match_id'] ?? 0);
        if ($matchId <= 0) {
            Response::json(['ok' => false, 'error' => 'Partida inválida.'], 400);
        }
        $words = StatsService::getUserMatchDetail($matchId, (int) $user['id']);
        Response::json(['ok' => true, 'words' => $words]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function toggleWord(array $config): never
    {
        $user = self::requireAuthJson();
        self::requireCsrfJson();
        $body = self::jsonBody();

        try {
            MatchService::toggleWordRejection(
                (int) ($body['round_id'] ?? 0),
                (int) ($body['word_id'] ?? 0),
                (int) $user['id'],
                $config
            );
            Response::json(['ok' => true]);
        } catch (\Throwable $e) {
            Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public static function rematch(): never
    {
        $user = self::requireAuthJson();
        self::requireCsrfJson();
        $body = self::jsonBody();

        try {
            $room = RoomService::findByCode((string) ($body['code'] ?? ''));
            if (!$room) {
                Response::json(['ok' => false, 'error' => 'Sala no encontrada.'], 404);
            }
            MatchService::rematchToLobby((int) $room['id'], (int) $user['id']);
            Response::json(['ok' => true]);
        } catch (\Throwable $e) {
            Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public static function searchUsers(): never
    {
        $user = self::requireAuthJson();
        $q = (string) ($_GET['q'] ?? '');
        $users = RoomService::searchInvitableUsers((int) $user['id'], $q);
        Response::json(['ok' => true, 'users' => $users]);
    }

    public static function invitePlayer(): never
    {
        $user = self::requireAuthJson();
        self::requireCsrfJson();
        $body = self::jsonBody();

        try {
            $room = RoomService::findByCode((string) ($body['code'] ?? ''));
            if (!$room) {
                Response::json(['ok' => false, 'error' => 'Sala no encontrada.'], 404);
            }
            $inv = RoomService::sendInvitation((int) $room['id'], (int) $user['id'], (string) ($body['target'] ?? ''));
            Response::json(['ok' => true, 'invitation' => $inv]);
        } catch (\Throwable $e) {
            Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public static function pendingInvitations(): never
    {
        $user = self::requireAuthJson();
        $invitations = RoomService::getPendingInvitations((int) $user['id']);
        Response::json(['ok' => true, 'invitations' => $invitations]);
    }

    public static function respondInvitation(): never
    {
        $user = self::requireAuthJson();
        self::requireCsrfJson();
        $body = self::jsonBody();

        try {
            $invId = (int) ($body['invitation_id'] ?? 0);
            $action = (string) ($body['action'] ?? 'decline');
            $code = RoomService::respondInvitation($invId, (int) $user['id'], $action);
            Response::json(['ok' => true, 'room_code' => $code]);
        } catch (\Throwable $e) {
            Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public static function roundPhoto(): never
    {
        $user = AuthService::currentUser();
        if (!$user) {
            http_response_code(401);
            exit('No autorizado');
        }

        $roundId = (int) ($_GET['round_id'] ?? 0);
        if ($roundId <= 0) {
            http_response_code(404);
            exit('No encontrada');
        }

        $relPath = MatchService::getRoundPhotoPath($roundId, (int) $user['id']);
        if ($relPath === null) {
            http_response_code(403);
            exit('Sin acceso');
        }

        $fullPath = dirname(__DIR__, 2) . '/storage/uploads/rounds/' . basename($relPath);
        if (!is_file($fullPath)) {
            http_response_code(404);
            exit('Foto no encontrada');
        }

        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        header('Content-Type: ' . $mime);
        header('Cache-Control: private, max-age=3600');
        header('Content-Length: ' . filesize($fullPath));
        readfile($fullPath);
        exit;
    }

    private static function saveUploadedDicePhoto(): ?string
    {
        if (empty($_FILES['dice_photo']) || !is_array($_FILES['dice_photo'])) {
            return null;
        }
        $file = $_FILES['dice_photo'];
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('No se pudo subir la foto de los dados.');
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($tmpPath === '' || $size <= 0 || $size > 3 * 1024 * 1024) {
            throw new \RuntimeException('La foto debe pesar menos de 3 MB.');
        }

        $imgInfo = @getimagesize($tmpPath);
        if ($imgInfo === false) {
            throw new \RuntimeException('El archivo seleccionado no es una imagen válida.');
        }

        $ext = match ($imgInfo[2] ?? 0) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => throw new \RuntimeException('Formato de imagen no soportado. Usá JPG, PNG o WebP.'),
        };

        $uploadDir = dirname(__DIR__, 2) . '/storage/uploads/rounds';
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
            throw new \RuntimeException('No se pudo preparar la carpeta de fotos.');
        }

        $filename = 'round_' . bin2hex(random_bytes(12)) . '.' . $ext;
        $destPath = $uploadDir . '/' . $filename;
        if (!move_uploaded_file($tmpPath, $destPath)) {
            throw new \RuntimeException('Error al guardar la foto de los dados.');
        }

        return 'rounds/' . $filename;
    }

    private static function requireAuthJson(): array
    {
        $user = AuthService::currentUser();
        if (!$user) {
            Response::json(['ok' => false, 'error' => 'Sesión expirada.'], 401);
        }
        return $user;
    }

    private static function requireCsrfJson(): void
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
        if (!Session::verifyCsrf(is_string($token) ? $token : null)) {
            Response::json(['ok' => false, 'error' => 'Token CSRF inválido. Recargá la página.'], 403);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return $_POST;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : $_POST;
    }
}
