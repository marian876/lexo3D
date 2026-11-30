<?php
declare(strict_types=1);

/**
 * Suite de pruebas de integración para LEXO.
 * Verifica flujo completo: usuarios, salas, reloj del servidor, normalización ñ/tildes,
 * privacidad en ronda activa, consenso, cierre idempotente, podio, logros y ranking.
 */

$rootPath = dirname(__DIR__);

spl_autoload_register(static function (string $class) use ($rootPath): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = $rootPath . '/app/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use App\Services\AuthService;
use App\Services\BotService;
use App\Services\DictionaryService;
use App\Services\MatchService;
use App\Services\RoomService;
use App\Services\StatsService;
use App\Support\Database;
use App\Support\WordNormalizer;

$config = require $rootPath . '/config/app.php';
DictionaryService::init($rootPath);

// Base SQLite en memoria aislada
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON;');
$schema = file_get_contents($rootPath . '/database/schema.sqlite.sql');
if ($schema === false) {
    fwrite(STDERR, "No se pudo leer schema.sqlite.sql\n");
    exit(1);
}
$pdo->exec($schema);
Database::setConnectionForTests($pdo, 'sqlite');

$passed = 0;
function assertTrue(bool $cond, string $msg): void
{
    global $passed;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    $passed++;
}

function assertThrows(callable $fn, string $msg): void
{
    global $passed;
    try {
        $fn();
        fwrite(STDERR, "FAIL (no lanzó excepción): {$msg}\n");
        exit(1);
    } catch (\Throwable $e) {
        $passed++;
    }
}

// 1. Normalización española: tildes vs Ñ
assertTrue(WordNormalizer::normalizeKey('árbol') === WordNormalizer::normalizeKey('ARBOL'), 'árbol y ARBOL deben coincidir para evitar duplicados');
assertTrue(WordNormalizer::normalizeKey('año') !== WordNormalizer::normalizeKey('ano'), 'año y ano deben permanecer distintos (Ñ != N)');
assertTrue(!WordNormalizer::validateFormat('ca12', 3)['ok'], 'Números deben ser rechazados');
assertTrue(!WordNormalizer::validateFormat('sol', 4)['ok'], 'Palabra más corta que minLength debe ser rechazada');

// 2. Diccionario español
assertTrue(DictionaryService::isAvailable(), 'El diccionario base debe estar disponible');
assertTrue(DictionaryService::exists('CAMINO'), 'CAMINO debe existir en el diccionario');
assertTrue(DictionaryService::exists('CAMINOS'), 'Plural regular CAMINOS debe validarse');

// 3. Usuarios y creación/unión de sala
$host = AuthService::loginAsGuest('María');
$guest2 = AuthService::loginAsGuest('Lucas');
assertTrue((int) $host['id'] !== (int) $guest2['id'], 'Cada invitado tiene su propio usuario');

$room = RoomService::createRoom((int) $host['id'], [
    'name' => 'Mesa Test',
    'round_count' => 1,
    'round_duration_seconds' => 60,
    'scoring_mode' => 'length',
    'validation_mode' => 'table',
    'min_word_length' => 3,
], $config);
assertTrue(str_starts_with($room['code'], 'LEX') && !str_contains($room['code'], '-'), 'El código de sala debe iniciar con LEX y no tener guion');
assertTrue(RoomService::normalizeCode('lex-4k8p') === 'LEX4K8P' && RoomService::normalizeCode('4k8p') === 'LEX4K8P', 'normalizeCode debe aceptar código con o sin guion y sin prefijo');

// No se puede iniciar con menos de 2 jugadores
assertThrows(fn () => MatchService::startMatch((int) $room['id'], (int) $host['id'], $config), 'No debe iniciar con 1 solo jugador');

RoomService::joinRoom((int) $guest2['id'], $room['code']);
$players = RoomService::getPlayers((int) $room['id']);
assertTrue(count($players) === 2, 'La sala debe tener 2 jugadores activos');

// 4. Inicio de partida y envío de palabras
$match = MatchService::startMatch((int) $room['id'], (int) $host['id'], $config);
$round = MatchService::getLatestRoundForMatch((int) $match['id']);
assertTrue($round !== null && $round['status'] === 'active', 'Ronda 1 debe estar activa');

$w1 = MatchService::submitWord((int) $round['id'], (int) $host['id'], 'relámpago', $config);
assertTrue($w1['points_awarded'] === 5, 'Palabra de 9 letras debe valer 5 puntos');
$w2 = MatchService::submitWord((int) $round['id'], (int) $host['id'], 'árbol', $config);
assertTrue($w2['points_awarded'] === 4, 'Palabra de 5 letras debe valer 4 puntos');

// Duplicado con diferente tilde/mayúscula debe rechazarse
assertThrows(fn () => MatchService::submitWord((int) $round['id'], (int) $host['id'], 'ARBOL', $config), 'ARBOL duplicado de árbol debe rechazarse');

// Segundo jugador envía palabra
MatchService::submitWord((int) $round['id'], (int) $guest2['id'], 'sol', $config);

// Privacidad: cada jugador ve solo sus palabras
$hostWords = MatchService::getPlayerRoundWords((int) $round['id'], (int) $host['id']);
$guestWords = MatchService::getPlayerRoundWords((int) $round['id'], (int) $guest2['id']);
assertTrue(count($hostWords) === 2 && count($guestWords) === 1, 'Cada jugador solo consulta sus propias palabras en ronda activa');

// Usuario externo no pertenece a la ronda
$intruder = AuthService::loginAsGuest('Intruso');
assertThrows(fn () => MatchService::submitWord((int) $round['id'], (int) $intruder['id'], 'casa', $config), 'Intruso no puede enviar palabras');

// 5. Cierre de ronda expirada, idempotencia, podio y estadísticas
$pdo->prepare('UPDATE rounds SET ends_at_ms = ? WHERE id = ?')->execute([Database::nowMs() - 1000, (int) $round['id']]);
assertThrows(fn () => MatchService::submitWord((int) $round['id'], (int) $host['id'], 'mesa', $config), 'No se aceptan palabras tras el cierre del tiempo');

// Llamar closeRound de nuevo debe ser idempotente (no duplicar recompensas)
MatchService::closeRound((int) $round['id'], $config);
MatchService::finalizeMatch((int) $match['id'], $config);

$hostStats = StatsService::getProfileSummary((int) $host['id'], $config);
assertTrue((int) $hostStats['stats']['matches_played'] === 1, 'Host debe tener 1 partida jugada');
assertTrue((int) $hostStats['stats']['matches_won'] === 1, 'Host debe tener 1 partida ganada');
assertTrue((int) $hostStats['stats']['stars_total'] >= 1, 'Host debe haber recibido estrellas por ganar');

$leaderboard = StatsService::getLeaderboard('points');
assertTrue(count($leaderboard) === 2 && (int) $leaderboard[0]['id'] === (int) $host['id'], 'Host debe liderar el ranking');
assertTrue(!array_key_exists('email', $leaderboard[0]), 'El ranking público nunca debe exponer email');

// 6. Modo práctica individual (1 jugador, sin sala de espera ni impacto en victorias/ranking)
$solo = AuthService::loginAsGuest('Solitario');
$practiceRoom = RoomService::createRoom((int) $solo['id'], [
    'name' => 'Modo práctica',
    'is_practice' => true,
    'round_count' => 1,
    'round_duration_seconds' => 60,
    'scoring_mode' => 'length',
    'validation_mode' => 'table',
    'min_word_length' => 3,
], $config);
assertTrue((int) $practiceRoom['max_players'] === 1, 'Modo práctica debe configurar max_players = 1');
assertThrows(fn () => RoomService::joinRoom((int) $host['id'], $practiceRoom['code']), 'Otro jugador no puede entrar al modo práctica individual');

$practiceMatch = MatchService::startMatch((int) $practiceRoom['id'], (int) $solo['id'], $config);
$practiceRound = MatchService::getLatestRoundForMatch((int) $practiceMatch['id']);
MatchService::submitWord((int) $practiceRound['id'], (int) $solo['id'], 'estrella', $config);
MatchService::closeRound((int) $practiceRound['id'], $config);

$soloStats = StatsService::getProfileSummary((int) $solo['id'], $config);
assertTrue((int) $soloStats['stats']['experience_total'] === 5, 'Práctica debe otorgar 5 XP');
assertTrue((int) $soloStats['stats']['matches_won'] === 0, 'Práctica no debe inflar victorias multijugador');
assertTrue((int) $soloStats['stats']['matches_played'] === 0, 'Práctica no debe inflar partidas competitivas');

// 7. Usuario registrado con Google (0 partidas) debe aparecer en el Ranking
$now = Database::nowUtc();
$pdo->prepare('INSERT INTO users (google_sub, email, display_name, is_guest, role, status, created_at, updated_at) VALUES (?, ?, ?, 0, ?, ?, ?, ?)')
    ->execute(['sub-test-123', 'reg@example.com', 'RegistradoNuevo', 'player', 'active', $now, $now]);
$leaderboardWithReg = StatsService::getLeaderboard('points');
$namesInBoard = array_column($leaderboardWithReg, 'display_name');
assertTrue(in_array('RegistradoNuevo', $namesInBoard, true), 'Usuario registrado debe aparecer en el ranking aunque tenga 0 partidas');

// 8. Configuración de sonido por sala (con sonido / sin sonido)
$silentRoom = RoomService::createRoom((int) $host['id'], [
    'name' => 'Sala Silenciosa',
    'sound_enabled' => '0',
], $config);
assertTrue((int) $silentRoom['sound_enabled'] === 0, 'Debe respetar sound_enabled = 0 al crear sala sin sonido');
assertTrue((int) $room['sound_enabled'] === 1, 'Por defecto sound_enabled debe ser 1');

// 9. Revisión al final de la partida: listado completo y rechazo por parte de los contrarios
$allWords = MatchService::getMatchAllRoundWords((int) $match['id']);
assertTrue(count($allWords) === 1 && count($allWords[0]['players']) === 2, 'Debe devolver las palabras de todos los participantes al finalizar');

// El propio jugador no puede rechazar su propia palabra
$hostWordId = (int) $w1['id'];
assertThrows(fn () => MatchService::toggleWordRejection((int) $round['id'], $hostWordId, (int) $host['id'], $config), 'Un jugador no puede rechazar su propia palabra');

// Un contrario (guest2) reclama la palabra del host y el host confirma el rechazo
MatchService::toggleWordRejection((int) $round['id'], $hostWordId, (int) $guest2['id'], $config);
MatchService::toggleWordRejection((int) $round['id'], $hostWordId, (int) $host['id'], $config);
$updatedStandings = MatchService::getMatchStandings((int) $match['id']);
$hostAfterReject = array_values(array_filter($updatedStandings, fn ($s) => (int) $s['user_id'] === (int) $host['id']))[0];
assertTrue((int) $hostAfterReject['valid_word_count'] === 1, 'Al confirmar el rechazo en 2P, el conteo válido del host debe bajar a 1');

// 10. Control de dados sin IA + Palabras únicas + Temática
$diceRoom = RoomService::createRoom((int) $host['id'], [
    'name' => 'Sala Pro',
    'round_count' => 1,
    'dice_control_enabled' => '1',
    'unique_words_mode' => '1',
    'theme_topic' => 'Naturaleza',
], $config);
RoomService::joinRoom((int) $guest2['id'], $diceRoom['code']);
assertTrue((int) $diceRoom['dice_control_enabled'] === 1 && (int) $diceRoom['unique_words_mode'] === 1, 'Debe guardar opciones de control de dados y palabras únicas');
assertTrue($diceRoom['theme_topic'] === 'Naturaleza', 'Debe guardar la temática de la sala');

// No deja iniciar sin letras de los dados
assertThrows(fn () => MatchService::startMatch((int) $diceRoom['id'], (int) $host['id'], $config, ''), 'Debe exigir letras de dados cuando dice_control_enabled = 1');

$diceMatch = MatchService::startMatch((int) $diceRoom['id'], (int) $host['id'], $config, 'A E L O R S T');
$diceRound = MatchService::getLatestRoundForMatch((int) $diceMatch['id']);
assertTrue($diceMatch['theme_topic_snapshot'] === 'Naturaleza', 'La partida debe guardar snapshot de temática');

// Valida letras disponibles y frecuencias
$okDice = MatchService::submitWord((int) $diceRound['id'], (int) $host['id'], 'sol', $config);
assertTrue($okDice['original_text'] === 'SOL', 'SOL puede formarse con AELORST');
assertThrows(fn () => MatchService::submitWord((int) $diceRound['id'], (int) $host['id'], 'casa', $config), 'CASA usa letra C que no está en los dados');
assertThrows(fn () => MatchService::submitWord((int) $diceRound['id'], (int) $host['id'], 'oso', $config), 'OSO usa dos O cuando solo hay una O');

// Ambos envían SOL y solo host envía ROTA -> al cerrar en modo palabras únicas, SOL se anula para ambos
MatchService::submitWord((int) $diceRound['id'], (int) $guest2['id'], 'sol', $config);
MatchService::submitWord((int) $diceRound['id'], (int) $host['id'], 'rota', $config);
MatchService::closeRound((int) $diceRound['id'], $config);

$hostRoundWords = MatchService::getPlayerRoundWords((int) $diceRound['id'], (int) $host['id']);
$solRow = array_values(array_filter($hostRoundWords, fn ($w) => $w['original_text'] === 'SOL'))[0];
$rotaRow = array_values(array_filter($hostRoundWords, fn ($w) => $w['original_text'] === 'ROTA'))[0];
assertTrue($solRow['validation_status'] === 'rejected', 'SOL repetida por ambos debe quedar rechazada en modo palabras únicas');
assertTrue($rotaRow['validation_status'] === 'valid', 'ROTA única debe seguir válida');

// 11. Récords personales y detalle de historial
$summaryWithRecords = StatsService::getProfileSummary((int) $host['id'], $config);
assertTrue(!empty($summaryWithRecords['longest_word']), 'El perfil debe incluir la palabra más larga');
assertTrue((int) $summaryWithRecords['best_round_words'] >= 1, 'El perfil debe calcular récord de palabras en una ronda');
$detail = StatsService::getUserMatchDetail((int) $diceMatch['id'], (int) $host['id']);
assertTrue(count($detail) === 2, 'El detalle de historial debe devolver las palabras registradas en esa partida');

// 12. Diccionario: appendWords omite duplicados existentes sin alterar words_es.txt
$dictRes = DictionaryService::appendWords(['camino', '123']);
assertTrue($dictRes['added'] === 0 && $dictRes['skipped'] === 2, 'appendWords debe omitir palabras ya existentes o inválidas');

// 13. Preferencia de privacidad: elegir aparecer o no en el Ranking público
$regUserId = (int) $pdo->query("SELECT id FROM users WHERE display_name = 'RegistradoNuevo' LIMIT 1")->fetchColumn();
AuthService::updateDisplayName($regUserId, 'RegistradoNuevo', false);
$boardHidden = array_column(StatsService::getLeaderboard('points'), 'display_name');
assertTrue(!in_array('RegistradoNuevo', $boardHidden, true), 'Si desactiva show_in_ranking, no debe aparecer en el ranking');

AuthService::updateDisplayName($regUserId, 'RegistradoNuevo', true);
$boardShown = array_column(StatsService::getLeaderboard('points'), 'display_name');
assertTrue(in_array('RegistradoNuevo', $boardShown, true), 'Si reactiva show_in_ranking, vuelve a aparecer en el ranking');

// 14. Modo a distancia con foto de los dados
$remoteRoom = RoomService::createRoom((int) $host['id'], [
    'name' => 'Sala a distancia',
    'round_count' => 2,
    'round_duration_seconds' => 60,
    'min_word_length' => 3,
    'remote_photo_mode' => 1,
], $config);
RoomService::joinRoom((int) $guest2['id'], $remoteRoom['code']);

assertThrows(fn () => MatchService::startMatch((int) $remoteRoom['id'], (int) $host['id'], $config), 'En modo a distancia no se puede iniciar sin foto de los dados');

$remoteMatch = MatchService::startMatch((int) $remoteRoom['id'], (int) $host['id'], $config, '', 'rounds/test_dice.jpg');
$remoteRound = MatchService::getLatestRoundForMatch((int) $remoteMatch['id']);
$remoteState = RoomService::getFullState($remoteRoom['code'], (int) $guest2['id'], $config);
assertTrue(!empty($remoteState['round']['dice_photo_url']), 'El estado de sala debe exponer dice_photo_url a los jugadores');
assertTrue(!array_key_exists('dice_photo_path', $remoteState['round']), 'El estado de sala no debe exponer la ruta interna en disco');
assertTrue(MatchService::getRoundPhotoPath((int) $remoteRound['id'], (int) $guest2['id']) === 'rounds/test_dice.jpg', 'Un jugador de la sala puede acceder a la foto');
assertTrue(MatchService::getRoundPhotoPath((int) $remoteRound['id'], $regUserId) === null, 'Un usuario ajeno a la sala no puede acceder a la foto');

// Verificar borrado automático de fotos al cerrar/abandonar la sala
$dummyPhotoDir = $rootPath . '/storage/uploads/rounds';
if (!is_dir($dummyPhotoDir)) {
    mkdir($dummyPhotoDir, 0755, true);
}
$dummyPhotoFile = $dummyPhotoDir . '/test_dice.jpg';
file_put_contents($dummyPhotoFile, 'dummy-jpg');
assertTrue(is_file($dummyPhotoFile), 'El archivo temporal de prueba debe existir antes de cerrar la sala');
RoomService::leaveRoom((int) $remoteRoom['id'], (int) $host['id']);
RoomService::leaveRoom((int) $remoteRoom['id'], (int) $guest2['id']);
assertTrue(!is_file($dummyPhotoFile), 'Al salir todos de la mesa, la foto debe borrarse del disco');
assertTrue(MatchService::getRoundPhotoPath((int) $remoteRound['id'], (int) $host['id']) === null, 'La ruta de foto debe quedar limpia en la base');

// 15. Consenso para rechazar palabras (2 jugadores vs 3 jugadores)
$voteRoom2p = RoomService::createRoom((int) $host['id'], [
    'name' => 'Consenso 2P',
    'round_count' => 1,
    'round_duration_seconds' => 60,
    'min_word_length' => 3,
], $config);
RoomService::joinRoom((int) $guest2['id'], $voteRoom2p['code']);
$voteMatch2p = MatchService::startMatch((int) $voteRoom2p['id'], (int) $host['id'], $config);
$voteRound2p = MatchService::getLatestRoundForMatch((int) $voteMatch2p['id']);
$w2p = MatchService::submitWord((int) $voteRound2p['id'], (int) $host['id'], 'MESA', $config);
MatchService::closeRound((int) $voteRound2p['id'], $config);

// En 2P, el reclamo del rival deja la palabra válida hasta que el autor acepte
MatchService::toggleWordRejection((int) $voteRound2p['id'], (int) $w2p['id'], (int) $guest2['id'], $config);
$res2pAfterClaim = MatchService::getRoundResultsWithWords((int) $voteRound2p['id']);
$hostRes2p = array_values(array_filter($res2pAfterClaim, fn ($r) => (int) $r['user_id'] === (int) $host['id']))[0];
assertTrue($hostRes2p['words'][0]['validation_status'] === 'valid' && (int) $hostRes2p['words'][0]['rival_votes'] === 1, 'En 2P el reclamo queda pendiente hasta que el autor acepte');

// El autor acepta el rechazo -> pasa a rejected
MatchService::toggleWordRejection((int) $voteRound2p['id'], (int) $w2p['id'], (int) $host['id'], $config);
$res2pAfterAccept = MatchService::getRoundResultsWithWords((int) $voteRound2p['id']);
$hostRes2pAcc = array_values(array_filter($res2pAfterAccept, fn ($r) => (int) $r['user_id'] === (int) $host['id']))[0];
assertTrue($hostRes2pAcc['words'][0]['validation_status'] === 'rejected', 'En 2P al aceptar el autor la palabra queda rechazada');

// En 3P, se anula por mayoría de rivales (2 de 2 rivales) sin necesitar al autor
$guest3 = AuthService::loginAsGuest('Sofía');
$voteRoom3p = RoomService::createRoom((int) $host['id'], [
    'name' => 'Consenso 3P',
    'round_count' => 1,
    'round_duration_seconds' => 60,
    'min_word_length' => 3,
], $config);
RoomService::joinRoom((int) $guest2['id'], $voteRoom3p['code']);
RoomService::joinRoom((int) $guest3['id'], $voteRoom3p['code']);
$voteMatch3p = MatchService::startMatch((int) $voteRoom3p['id'], (int) $host['id'], $config);
$voteRound3p = MatchService::getLatestRoundForMatch((int) $voteMatch3p['id']);
$w3p = MatchService::submitWord((int) $voteRound3p['id'], (int) $host['id'], 'CASA', $config);
MatchService::closeRound((int) $voteRound3p['id'], $config);

MatchService::toggleWordRejection((int) $voteRound3p['id'], (int) $w3p['id'], (int) $guest2['id'], $config);
$res3pOne = MatchService::getRoundResultsWithWords((int) $voteRound3p['id']);
$hostRes3pOne = array_values(array_filter($res3pOne, fn ($r) => (int) $r['user_id'] === (int) $host['id']))[0];
assertTrue($hostRes3pOne['words'][0]['validation_status'] === 'valid', 'En 3P un solo voto de rival no alcanza mayoría');

MatchService::toggleWordRejection((int) $voteRound3p['id'], (int) $w3p['id'], (int) $guest3['id'], $config);
$res3pTwo = MatchService::getRoundResultsWithWords((int) $voteRound3p['id']);
$hostRes3pTwo = array_values(array_filter($res3pTwo, fn ($r) => (int) $r['user_id'] === (int) $host['id']))[0];
assertTrue($hostRes3pTwo['words'][0]['validation_status'] === 'rejected', 'En 3P la mayoría de rivales anula la palabra automáticamente');

// 16. Invitaciones directas in-app (popup en vivo)
$invRoom = RoomService::createRoom((int) $host['id'], ['name' => 'Sala Popup'], $config);
$sentInv = RoomService::sendInvitation((int) $invRoom['id'], (int) $host['id'], $guest2['display_name']);
assertTrue(!empty($sentInv['id']), 'Debe crear la invitación directa');
$pendingForGuest = RoomService::getPendingInvitations((int) $guest2['id']);
assertTrue(count($pendingForGuest) === 1 && $pendingForGuest[0]['room_code'] === $invRoom['code'], 'El destinatario debe ver su invitación pendiente');
$acceptedCode = RoomService::respondInvitation((int) $sentInv['id'], (int) $guest2['id'], 'accept');
assertTrue($acceptedCode === $invRoom['code'], 'Al aceptar debe devolver el código de la sala');
assertTrue(count(RoomService::getPendingInvitations((int) $guest2['id'])) === 0, 'Después de aceptar ya no debe quedar pendiente');

// 17. Práctica adaptativa contra Lexito
$lexito = BotService::getOrCreateLexitoUser();
assertTrue((int) $lexito['show_in_ranking'] === 0, 'Lexito no debe aparecer en el ranking público');
$botRoom = RoomService::createRoom((int) $host['id'], [
    'name' => 'Práctica vs Lexito',
    'is_practice' => false,
    'max_players' => 2,
    'round_count' => 1,
    'round_duration_seconds' => 60,
], $config);
RoomService::joinRoom((int) $lexito['id'], $botRoom['code']);
$botMatch = MatchService::startMatch((int) $botRoom['id'], (int) $host['id'], $config);
$botRound = MatchService::getLatestRoundForMatch((int) $botMatch['id']);
MatchService::submitWord((int) $botRound['id'], (int) $host['id'], 'CAMINO', $config);
MatchService::closeRound((int) $botRound['id'], $config);

$botRoundWords = MatchService::getPlayerRoundWords((int) $botRound['id'], (int) $lexito['id']);
assertTrue(count($botRoundWords) >= 2 && count($botRoundWords) <= 25, 'Lexito debe generar palabras reales dentro del rango adaptativo');
$boardNames = array_column(StatsService::getLeaderboard('points'), 'display_name');
assertTrue(!in_array('🤖 Lexito', $boardNames, true), 'Lexito nunca debe aparecer en el ranking');

$autoTier = BotService::computeTargetAndTier((int) $host['id'], 60, 10, 'auto');
$easyTier = BotService::computeTargetAndTier((int) $host['id'], 60, 10, 'easy');
$hardTier = BotService::computeTargetAndTier((int) $host['id'], 60, 10, 'hard');
assertTrue(str_starts_with($autoTier['label'], 'Auto · '), 'En modo Auto debe indicar el nivel en el que se encuentra');
assertTrue($easyTier['label'] === 'Principiante' && $hardTier['label'] === 'Experto' && $hardTier['target'] > $easyTier['target'], 'Los niveles fijos deben escalar correctamente');

echo "ALL TESTS PASSED ({$passed} assertions)\n";
