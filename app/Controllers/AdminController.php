<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\AuthService;
use App\Services\DictionaryService;
use App\Support\Response;
use App\Support\Session;
use App\Support\WordNormalizer;

final class AdminController
{
    /**
     * @param array<string, mixed> $config
     */
    public static function dictionary(array $config): void
    {
        $user = self::requireAdmin();
        $search = trim((string) ($_GET['buscar'] ?? ''));
        $searchResult = null;
        if ($search !== '') {
            $norm = WordNormalizer::normalizeKey($search);
            $searchResult = [
                'query' => $search,
                'exists' => $norm !== '' && DictionaryService::exists($norm),
            ];
        }

        PageController::renderView('admin_dictionary', [
            'title' => 'Administrar diccionario — LEXO3D',
            'user' => $user,
            'dictCount' => DictionaryService::wordCount(),
            'searchResult' => $searchResult,
            'config' => $config,
        ]);
    }

    public static function addWords(): never
    {
        self::requireAdmin();
        if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
            Session::flash('error', 'Token inválido.');
            Response::redirect('/admin/diccionario');
        }

        $raw = (string) ($_POST['words'] ?? '');
        $tokens = preg_split('/[\s,;]+/u', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (empty($tokens)) {
            Session::flash('error', 'Pegá al menos una palabra para agregar.');
            Response::redirect('/admin/diccionario');
        }

        try {
            $res = DictionaryService::appendWords($tokens);
            Session::flash(
                'success',
                "Se agregaron {$res['added']} palabras nuevas (omitidas por duplicadas/inválidas: {$res['skipped']}). Total actual: {$res['total']}."
            );
        } catch (\Throwable $e) {
            Session::flash('error', $e->getMessage());
        }
        Response::redirect('/admin/diccionario');
    }

    private static function requireAdmin(): array
    {
        $user = AuthService::currentUser();
        if (!$user || ($user['role'] ?? 'player') !== 'admin') {
            Session::flash('error', 'Acceso reservado para administradores.');
            Response::redirect('/');
        }
        return $user;
    }
}
