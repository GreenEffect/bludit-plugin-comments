<?php
/**
 * Plugin Comments — Système de commentaires pour Bludit v3
 * Fichiers JSON, modération, CSRF, rate limiting
 *
 * @author   Green Effect
 * @contact  contact@green-effect.fr
 * @website  https://www.green-effect.fr
 * @version  1.4.1
 * @license  CC BY-SA 4.0
 */

class pluginComments extends Plugin {
    // Duree de validite d'un challenge ALTCHA (secondes).
    private const ALTCHA_CHALLENGE_TTL = 1200;

    /** Nom du custom field Bludit pilotant l'activation des commentaires par page. */
    private const CUSTOM_FIELD = 'blcComments';

    /** Valeurs autorisees pour le nombre d'elements par page dans l'administration. */
    private const ADMIN_PER_PAGE_OPTIONS = [5, 10, 20, 50, 100];
    private const ADMIN_PER_PAGE_DEFAULT = 10;

    /** Longueur maximale du format de date personnalise (syntaxe PHP date()). */
    private const DATE_FORMAT_MAX_LENGTH = 50;

    /** @var array<string, array>|null Index cle nettoyee => page Bludit (cache par requete). */
    private ?array $storageKeyIndex = null;

    private $frontCommentsRendered = false;
    private $cachedTranslations = null;

    private function safeLength(string $value): int
    {
        return function_exists('mb_strlen') ? (int) mb_strlen($value) : strlen($value);
    }

    private function safeSubstr(string $value, int $start, int $length): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, $start, $length, 'UTF-8');
        }
        // Fallback sans mbstring : decoupe sur les caracteres UTF-8 complets.
        if (preg_match_all('/./us', $value, $m)) {
            return implode('', array_slice($m[0], $start, $length));
        }
        return substr($value, $start, $length);
    }

    private function safeToLower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    private function safePos(string $haystack, string $needle)
    {
        return function_exists('mb_strpos') ? mb_strpos($haystack, $needle) : strpos($haystack, $needle);
    }

    private function normalizeEmail(string $value): string
    {
        $email = trim($this->safeToLower($value));
        if ($email === '') {
            return '';
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }

    private function currentLocale(): string
    {
        $candidates = [];

        if (defined('LANGUAGE')) {
            $candidates[] = (string) LANGUAGE;
        }
        if (defined('LOCALE')) {
            $candidates[] = (string) LOCALE;
        }
        if (defined('LANG')) {
            $candidates[] = (string) LANG;
        }

        global $site;
        if (isset($site) && is_object($site)) {
            if (method_exists($site, 'language')) {
                try {
                    $candidates[] = (string) $site->language();
                } catch (Throwable $e) {}
            }
            if (method_exists($site, 'getField')) {
                try {
                    $candidates[] = (string) $site->getField('language');
                } catch (Throwable $e) {}
            }
        }

        // Fallback robuste: lire la config site directement.
        if (defined('PATH_DATABASES')) {
            $siteDbFile = PATH_DATABASES . 'site.php';
            if (file_exists($siteDbFile)) {
                $raw = @file_get_contents($siteDbFile);
                if (is_string($raw) && $raw !== '') {
                    if (preg_match('/"language"\s*:\s*"([^"]+)"/i', $raw, $m)) {
                        $candidates[] = (string) $m[1];
                    }
                }
            }
        }

        foreach ($candidates as $candidate) {
            $candidate = strtolower(trim((string) $candidate));
            if ($candidate === '') {
                continue;
            }
            if (strpos($candidate, 'fr') === 0) {
                return 'fr_FR';
            }
            if (strpos($candidate, 'cs') === 0) {
                return 'cs_CZ';
            }
            if (strpos($candidate, 'de') === 0) {
                return 'de_DE';
            }
            if (strpos($candidate, 'en') === 0) {
                return 'en';
            }
        }

        return 'en';
    }

    private function loadTranslationsForLocale(string $locale): array
    {
        $file = __DIR__ . DS . 'languages' . DS . $locale . '.json';
        if (!file_exists($file)) {
            return [];
        }
        $json = json_decode((string) file_get_contents($file), true);
        return is_array($json) ? $json : [];
    }

    private function translations(): array
    {
        if (is_array($this->cachedTranslations)) {
            return $this->cachedTranslations;
        }

        $en = $this->loadTranslationsForLocale('en');
        $locale = $this->currentLocale();
        $localized = $locale === 'en' ? [] : $this->loadTranslationsForLocale($locale);

        $base = isset($en['strings']) && is_array($en['strings']) ? $en['strings'] : [];
        $extra = isset($localized['strings']) && is_array($localized['strings']) ? $localized['strings'] : [];

        $this->cachedTranslations = array_merge($base, $extra);
        return $this->cachedTranslations;
    }

    public function t(string $key, array $replace = []): string
    {
        $translations = $this->translations();
        $message = isset($translations[$key]) ? (string) $translations[$key] : $key;

        foreach ($replace as $k => $v) {
            $message = str_replace('{' . $k . '}', (string) $v, $message);
        }

        return $message;
    }

    private function runtimeSettingsFile(): string
    {
        return $this->commentsBasePath() . 'runtime-settings.json';
    }

    // ──────────────────────────────────────────────
    //  FICHIERS : VERROUS ET ÉCRITURES ATOMIQUES
    // ──────────────────────────────────────────────

    /**
     * Execute $callback sous verrou exclusif (flock sur un fichier .lock dedie).
     * Serialise les cycles lecture-modification-ecriture concurrents.
     * Si le verrou ne peut pas etre obtenu, le callback s'execute quand meme
     * (comportement identique a l'absence de verrou plutot qu'un echec).
     */
    private function withLock(string $lockFile, callable $callback)
    {
        $handle = @fopen($lockFile, 'c');
        $locked = $handle !== false && flock($handle, LOCK_EX);

        try {
            return $callback();
        } finally {
            if ($locked) {
                flock($handle, LOCK_UN);
            }
            if ($handle !== false) {
                fclose($handle);
            }
        }
    }

    /**
     * Ecrit un fichier de facon atomique (fichier temporaire + rename) :
     * un lecteur concurrent voit l'ancienne ou la nouvelle version, jamais
     * un contenu tronque.
     */
    private function writeFileAtomic(string $file, string $content): bool
    {
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $content) === false) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    private function readJsonFile(string $file): array
    {
        if (!file_exists($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    private function writeJsonFile(string $file, array $data, int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE): bool
    {
        $json = json_encode($data, $flags);
        if (!is_string($json)) {
            return false;
        }
        return $this->writeFileAtomic($file, $json);
    }

    /**
     * Lecture-modification-ecriture d'un fichier JSON sous verrou exclusif.
     * $mutator recoit les donnees par reference ; sa valeur de retour est renvoyee.
     */
    private function updateJsonFile(string $file, callable $mutator, int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    {
        return $this->withLock($file . '.lock', function () use ($file, $mutator, $flags) {
            $data = $this->readJsonFile($file);
            $result = $mutator($data);
            $this->writeJsonFile($file, $data, $flags);
            return $result;
        });
    }

    private function loadRuntimeSettings(): array
    {
        return $this->readJsonFile($this->runtimeSettingsFile());
    }

    private function getIntSetting(string $key, int $default): int
    {
        $runtime = $this->loadRuntimeSettings();
        if (array_key_exists($key, $runtime)) {
            return (int) $runtime[$key];
        }

        $value = $this->getValue($key);
        if ($value === null || $value === '') {
            return $default;
        }

        return (int) $value;
    }

    private function getStringSetting(string $key, string $default): string
    {
        $runtime = $this->loadRuntimeSettings();
        if (array_key_exists($key, $runtime)) {
            return (string) $runtime[$key];
        }

        $value = $this->getValue($key);
        if ($value === null || $value === '') {
            return $default;
        }

        return (string) $value;
    }

    private function getBoolSetting(string $key, bool $default): bool
    {
        return $this->getIntSetting($key, $default ? 1 : 0) === 1;
    }

    /**
     * Sauvegarde des reglages (appelee par Bludit depuis configure-plugin).
     *
     * Bludit n'appelle post() qu'apres checkRole(['admin']) et la validation
     * de son tokenCSRF : c'est le seul point d'entree sur pour ecrire les
     * reglages runtime (init() s'execute avant ces controles).
     */
    public function post()
    {
        $result = parent::post();
        $this->syncRuntimeSettingsFromAdminPost();
        return $result;
    }

    private function syncRuntimeSettingsFromAdminPost(): void
    {
        $settingsKeys = ['requireApproval', 'defaultEnabled', 'commentsPerPage', 'minCommentLength', 'maxCommentLength', 'rateLimitSeconds', 'commentOrder', 'altchaAlgorithm', 'adminPerPage', 'dateFormat'];
        $hasSettingsPost = false;
        foreach ($settingsKeys as $k) {
            if (array_key_exists($k, $_POST)) {
                $hasSettingsPost = true;
                break;
            }
        }

        if (!$hasSettingsPost) {
            return;
        }

        $rateChanged = $this->updateJsonFile($this->runtimeSettingsFile(), function (array &$current) {
            $oldRate = isset($current['rateLimitSeconds']) ? (int) $current['rateLimitSeconds'] : null;

            // Checkbox non soumis => valeur false explicite
            $current['requireApproval']  = !empty($_POST['requireApproval']) ? 1 : 0;
            $current['defaultEnabled']   = !empty($_POST['defaultEnabled']) ? 1 : 0;
            $current['commentsPerPage']  = max(1, (int) ($_POST['commentsPerPage'] ?? 10));
            $current['minCommentLength'] = max(1, (int) ($_POST['minCommentLength'] ?? 10));
            // Un maximum inferieur au minimum rendrait tout commentaire impossible.
            $current['maxCommentLength'] = max($current['minCommentLength'], (int) ($_POST['maxCommentLength'] ?? 1000));
            $current['rateLimitSeconds'] = max(0, (int) ($_POST['rateLimitSeconds'] ?? 300));
            $rawOrder = isset($_POST['commentOrder']) ? (string) $_POST['commentOrder'] : 'desc';
            $current['commentOrder'] = in_array($rawOrder, ['asc', 'desc'], true) ? $rawOrder : 'desc';
            $rawAlgo = isset($_POST['altchaAlgorithm']) ? strtoupper((string) $_POST['altchaAlgorithm']) : 'SHA-256';
            $current['altchaAlgorithm'] = in_array($rawAlgo, ['SHA-256', 'SHA-384', 'SHA-512'], true) ? $rawAlgo : 'SHA-256';
            $current['adminPerPage'] = $this->normalizeAdminPerPage((int) ($_POST['adminPerPage'] ?? self::ADMIN_PER_PAGE_DEFAULT));
            $current['dateFormat'] = $this->normalizeDateFormat((string) ($_POST['dateFormat'] ?? ''));

            return $oldRate !== null && $oldRate !== (int) $current['rateLimitSeconds'];
        });

        // Purger les quotas existants si le delai change.
        if ($rateChanged) {
            $this->updateJsonFile($this->rateLimitsFile(), function (array &$data) {
                $data = [];
            }, 0);
        }
    }

    private function normalizeAdminPerPage(int $value): int
    {
        return in_array($value, self::ADMIN_PER_PAGE_OPTIONS, true) ? $value : self::ADMIN_PER_PAGE_DEFAULT;
    }

    /** Format de date : sans caracteres de controle, longueur bornee ; vide = format par defaut. */
    private function normalizeDateFormat(string $format): string
    {
        $format = preg_replace('/[\x00-\x1F\x7F]/u', '', $format);
        if (!is_string($format)) {
            return ''; // UTF-8 invalide
        }
        return trim($this->safeSubstr(trim($format), 0, self::DATE_FORMAT_MAX_LENGTH));
    }

    /**
     * Date d'un commentaire pour l'affichage front (texte brut, a echapper).
     * Format personnalise : syntaxe PHP date(), noms de mois et de jours
     * traduits par Bludit. Format vide : affichage historique (29/04/2026 a 11h51).
     */
    public function formatCommentDate(string $date): string
    {
        $ts = strtotime($date);
        if ($ts === false) {
            return $date;
        }

        $format = $this->normalizeDateFormat($this->getStringSetting('dateFormat', ''));
        if ($format === '') {
            return date('d/m/Y', $ts) . ' ' . $this->t('front_date_separator') . ' ' . date('H\hi', $ts);
        }

        $output = date($format, $ts);
        global $L;
        if (isset($L) && is_object($L) && class_exists('Date') && method_exists('Date', 'translate')) {
            $output = Date::translate($output);
        }
        return $output;
    }

    private function rateLimitsFile(): string
    {
        return $this->commentsBasePath() . 'rate_limits.json';
    }

    // ──────────────────────────────────────────────
    //  INITIALISATION
    // ──────────────────────────────────────────────

    public function init()
    {
        // Démarrer la session tôt pour fiabiliser CSRF + flash front.
        // Sans cela, selon le hook/theme, la session peut démarrer trop tard.
        $this->startSession();

        $this->dbFields = [
            'requireApproval'  => 1,
            'defaultEnabled'   => 0,
            'commentsPerPage'  => 10,
            'minCommentLength' => 10,
            'maxCommentLength' => 1000,
            'rateLimitSeconds' => 300,
            'commentOrder'      => 'desc',
            'adminPerPage'     => self::ADMIN_PER_PAGE_DEFAULT,
            'altchaAlgorithm'  => 'SHA-256',
            'altchaSecret'     => '',
            'smtpEnabled'      => 0,
            'smtpHost'         => '',
            'smtpPort'         => 587,
            'smtpEncryption'   => 'tls',
            'smtpAuth'         => 1,
            'smtpUsername'     => '',
            'smtpPassword'     => '',
            'smtpFromEmail'    => '',
            'smtpFromName'     => '',
            'adminNotifyEmail' => '',
            'checkForUpdates'  => 0,
            'dateFormat'       => '',
        ];

        // Créer le répertoire de données
        $this->ensureDir($this->commentsBasePath());

        // Migration de la clé HMAC Altcha depuis le fichier legacy vers dbFields.
        // S'exécute une seule fois, dès le premier chargement, sans dépendre du widget JS.
        $this->migrateAltchaSecret();

        // Endpoint de challenge ALTCHA (standalone, servi par le plugin)
        if (isset($_GET['blc_altcha']) && $_GET['blc_altcha'] === 'challenge') {
            $this->outputAltchaChallenge();
            exit;
        }

        // ── Desabonnement (lien des e-mails de notification) ─────────
        if (isset($_GET['blc_unsubscribe'])) {
            $this->handleUnsubscribeRequest();
            exit;
        }

        // ── Soumission commentaire (front) ─────────
        if (!empty($_POST['bl_comment_submit'])) {
            $this->processCommentSubmission();
        }

        // ── Actions admin ──────────────────────────
        // Moderation, purge et test SMTP : reserves au role admin.
        if (!empty($_POST['bl_comment_action']) && $this->isUserLogged()) {
            if (!$this->canManageComments()) {
                $this->rejectAdminForbiddenRequest();
            }
            if (!$this->validateCsrf((string) ($_POST['csrf_token'] ?? ''))) {
                $this->rejectAdminCsrfRequest();
            }
            $this->processAdminAction();
        }

        // ── Toggle commentaires (AJAX éditeur) ─────
        // Activation par page : roles admin et editor (gestion de toutes les pages).
        if (!empty($_POST['bl_toggle_comments']) && $this->isUserLogged()) {
            if (!$this->canTogglePageComments()) {
                $this->rejectAdminForbiddenRequest();
            }
            if (!$this->validateCsrf((string) ($_POST['csrf_token'] ?? ''))) {
                $this->rejectAdminCsrfRequest();
            }
            $key     = $this->cleanKey($_POST['page_key'] ?? '');
            $enabled = !empty($_POST['enabled']);
            if ($key === '') {
                http_response_code(400);
                header('Content-Type: application/json');
                echo json_encode(['ok' => false]);
                exit;
            }
            $this->setPageCommentsEnabled($key, $enabled);
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => true, 'enabled' => $enabled]);
                exit;
            }
        }

        // ── Activation en masse (onglet Pages, AJAX) ─────
        // Memes controles que le toggle unitaire ; seules les pages Bludit existantes sont prises en compte.
        if (!empty($_POST['bl_toggle_comments_bulk']) && $this->isUserLogged()) {
            if (!$this->canTogglePageComments()) {
                $this->rejectAdminForbiddenRequest();
            }
            if (!$this->validateCsrf((string) ($_POST['csrf_token'] ?? ''))) {
                $this->rejectAdminCsrfRequest();
            }
            $enabled = !empty($_POST['enabled']);
            $keys    = $this->filterBulkPageKeys($_POST['page_keys'] ?? null);
            header('Content-Type: application/json');
            if (empty($keys)) {
                http_response_code(400);
                echo json_encode(['ok' => false]);
                exit;
            }
            $this->setPagesCommentsEnabled($keys, $enabled);
            echo json_encode(['ok' => true, 'enabled' => $enabled, 'count' => count($keys)]);
            exit;
        }
    }

    // ──────────────────────────────────────────────
    //  CHEMINS
    // ──────────────────────────────────────────────

    private function commentsBasePath(): string
    {
        return PATH_DATABASES . 'bl-plugin-comments' . DS;
    }

    private function pluginDbFilePath(): string
    {
        return PATH_PLUGINS_DATABASES . $this->directoryName . DS . 'db.php';
    }

    private function loadPluginDbFromDisk(): array
    {
        $dbFile = $this->pluginDbFilePath();
        if (!file_exists($dbFile)) {
            return [];
        }

        $raw = @file_get_contents($dbFile);
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $jsonStart = strpos($raw, '{');
        if ($jsonStart === false) {
            return [];
        }

        $parsed = json_decode(substr($raw, $jsonStart), true);
        return is_array($parsed) ? $parsed : [];
    }

    private function savePluginDbToDisk(array $db): void
    {
        $dbFile = $this->pluginDbFilePath();
        $raw = file_exists($dbFile) ? (string) @file_get_contents($dbFile) : '';
        $jsonStart = strpos($raw, '{');
        $prefix = $jsonStart === false
            ? "<?php defined('BLUDIT') or die('Bludit CMS.');\n"
            : substr($raw, 0, $jsonStart);

        $json = json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || $json === '') {
            return;
        }

        $this->writeFileAtomic($dbFile, $prefix . $json);
    }

    private function persistPluginDbField(string $key, string $value): void
    {
        if (method_exists($this, 'setValue')) {
            $this->setValue($key, $value);
        }

        $this->withLock($this->commentsBasePath() . 'plugin-db.lock', function () use ($key, $value) {
            $db = $this->loadPluginDbFromDisk();
            $db[$key] = $value;
            $this->savePluginDbToDisk($db);
        });
    }

    private function pageDir(string $key): string
    {
        return $this->commentsBasePath() . $this->cleanKey($key) . DS;
    }

    private function ensurePageDir(string $key): string
    {
        return $this->ensureDir($this->pageDir($key));
    }

    // Creation tolerante aux requetes concurrentes (le dossier peut
    // apparaitre entre la verification et le mkdir).
    private function ensureDir(string $dir): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            error_log('bl-plugin-comments: unable to create directory ' . $dir);
        }
        return $dir;
    }

    private function cleanKey(string $key): string
    {
        return preg_replace('/[^a-zA-Z0-9_\-]/', '_', $key);
    }

    /**
     * Retrouve la page Bludit correspondant a une cle de stockage (cle nettoyee).
     * Les cles contenant des caracteres non ASCII (accents, emoji) sont stockees
     * sous leur forme nettoyee : la correspondance directe echoue alors.
     */
    private function findBluditPageByStorageKey(string $storageKey, array $allPages): ?array
    {
        if (isset($allPages[$storageKey])) {
            return $allPages[$storageKey];
        }
        if ($this->storageKeyIndex === null) {
            $this->storageKeyIndex = [];
            foreach ($allPages as $key => $data) {
                $clean = $this->cleanKey((string) $key);
                if (!isset($this->storageKeyIndex[$clean])) {
                    $this->storageKeyIndex[$clean] = $data;
                }
            }
        }
        return $this->storageKeyIndex[$storageKey] ?? null;
    }

    // ──────────────────────────────────────────────
    //  STOCKAGE COMMENTAIRES
    // ──────────────────────────────────────────────

    public function loadComments(string $pageKey, string $status = 'approved'): array
    {
        return $this->readJsonFile($this->pageDir($pageKey) . $status . '.json');
    }

    private function saveComments(string $pageKey, array $comments, string $status): void
    {
        $this->ensurePageDir($pageKey);
        $this->writeJsonFile($this->pageDir($pageKey) . $status . '.json', array_values($comments));
    }

    /**
     * Execute $callback sous verrou exclusif sur les commentaires d'une page
     * (pending.json et approved.json, modifies ensemble lors d'une approbation).
     */
    private function withPageLock(string $pageKey, callable $callback)
    {
        $dir = $this->ensurePageDir($pageKey);
        return $this->withLock($dir . '.lock', $callback);
    }

    // ──────────────────────────────────────────────
    //  PARAMÈTRES PAR PAGE
    // ──────────────────────────────────────────────

    private function pageSettingsFile(): string
    {
        return $this->commentsBasePath() . 'page-settings.json';
    }

    private function loadPageSettings(): array
    {
        return $this->readJsonFile($this->pageSettingsFile());
    }

    public function isCommentsEnabled(string $pageKey): bool
    {
        $storageKey = $this->cleanKey($pageKey);
        $s = $this->loadPageSettings();
        if (isset($s[$storageKey]['enabled'])) {
            return (bool) $s[$storageKey]['enabled'];
        }
        return $this->defaultCommentsEnabled() && !$this->isStaticPage($pageKey);
    }

    /**
     * Etat des pages sans reglage propre (nouvelles pages ou jamais basculees).
     * Les pages statiques n'en heritent pas (absentes de l'onglet Pages) :
     * elles s'activent une par une depuis l'editeur.
     */
    public function defaultCommentsEnabled(): bool
    {
        return $this->getBoolSetting('defaultEnabled', false);
    }

    /** Cle Bludit ou cle de stockage nettoyee. */
    private function isStaticPage(string $pageKey): bool
    {
        global $pages;
        if (!isset($pages) || !is_object($pages) || !isset($pages->db) || !is_array($pages->db)) {
            return false;
        }
        if (isset($pages->db[$pageKey])) {
            return (string) ($pages->db[$pageKey]['type'] ?? '') === 'static';
        }
        foreach ($pages->db as $key => $data) {
            if ((string) ($data['type'] ?? '') === 'static' && $this->cleanKey((string) $key) === $pageKey) {
                return true;
            }
        }
        return false;
    }

    /**
     * Cles recues pour l'activation en masse : tableau de chaines, pages Bludit
     * existantes uniquement, nettoyees et dedoublonnees.
     *
     * @param mixed $raw
     * @return string[]
     */
    private function filterBulkPageKeys($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $known = $this->getBluditPages();
        $keys  = [];
        foreach ($raw as $key) {
            if (!is_string($key) || !isset($known[$key])) {
                continue;
            }
            $clean = $this->cleanKey($key);
            if ($clean !== '') {
                $keys[$clean] = true;
            }
        }
        return array_keys($keys);
    }

    /**
     * Active ou desactive les commentaires sur plusieurs pages en une seule
     * ecriture verrouillee de page-settings.json.
     *
     * @param string[] $pageKeys cles deja nettoyees
     */
    private function setPagesCommentsEnabled(array $pageKeys, bool $enabled): void
    {
        $this->updateJsonFile($this->pageSettingsFile(), function (array &$s) use ($pageKeys, $enabled) {
            foreach ($pageKeys as $pageKey) {
                $s[$pageKey]['enabled'] = $enabled;
            }
        });
    }

    private function setPageCommentsEnabled(string $pageKey, bool $enabled): void
    {
        $pageKey = $this->cleanKey($pageKey);
        $this->updateJsonFile($this->pageSettingsFile(), function (array &$s) use ($pageKey, $enabled) {
            $s[$pageKey]['enabled'] = $enabled;
        });
    }

    // ──────────────────────────────────────────────
    //  CSRF
    // ──────────────────────────────────────────────

    private function csrfToken(): string
    {
        $this->startSession();
        if (empty($_SESSION['bl_comments_csrf'])) {
            $_SESSION['bl_comments_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['bl_comments_csrf'];
    }

    private function validateCsrf(string $token): bool
    {
        $this->startSession();
        return !empty($_SESSION['bl_comments_csrf'])
            && hash_equals($_SESSION['bl_comments_csrf'], $token);
    }

    private function rejectAdminCsrfRequest(): void
    {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            http_response_code(403);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'ok' => false,
                'message' => $this->t('flash_csrf_error'),
            ]);
            exit;
        }

        header('Location: ' . HTML_PATH_ADMIN_ROOT . 'configure-plugin/pluginComments#tab-settings');
        exit;
    }

    private function rejectAdminForbiddenRequest(): void
    {
        http_response_code(403);
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'ok' => false,
                'message' => $this->t('flash_forbidden'),
            ]);
            exit;
        }

        header('Location: ' . HTML_PATH_ADMIN_ROOT . 'dashboard');
        exit;
    }

    // ──────────────────────────────────────────────
    //  SESSION HELPERS
    // ──────────────────────────────────────────────

    private function startSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    private function setFlash(string $type, string $msg): void
    {
        $this->startSession();
        $_SESSION['bl_comment_flash_' . $type] = $msg;
    }

    private function getFlash(string $type): string
    {
        $this->startSession();
        $key = 'bl_comment_flash_' . $type;
        $val = $_SESSION[$key] ?? '';
        unset($_SESSION[$key]);
        return $val;
    }

    // ──────────────────────────────────────────────
    //  RATE LIMITING
    // ──────────────────────────────────────────────

    private function isRateLimited(string $ip): bool
    {
        $limit = $this->getIntSetting('rateLimitSeconds', 300);
        if ($limit <= 0) {
            return false;
        }

        $now = time();
        $key = md5($ip);

        // Sous verrou : deux requetes simultanees de la meme IP ne peuvent pas
        // passer toutes les deux.
        return $this->updateJsonFile($this->rateLimitsFile(), function (array &$data) use ($now, $key, $limit) {
            // Purge entries expirées
            foreach ($data as $k => $ts) {
                if ($now - (int) $ts > $limit) {
                    unset($data[$k]);
                }
            }

            if (isset($data[$key])) {
                return true;
            }

            $data[$key] = $now;
            return false;
        }, 0);
    }

    // ──────────────────────────────────────────────
    //  MARKDOWN LÉGER
    // ──────────────────────────────────────────────

    public function parseMarkdown(string $text): string
    {
        $text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        // Bold
        $text = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $text);
        // Italic
        $text = preg_replace('/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/s', '<em>$1</em>', $text);
        // Inline code
        $text = preg_replace('/`([^`\r\n]+)`/', '<code>$1</code>', $text);
        // Liens
        $text = preg_replace(
            '/\[([^\]]+)\]\((https?:\/\/[^)]+)\)/',
            '<a href="$2" rel="nofollow noopener" target="_blank">$1</a>',
            $text
        );
        // Sauts de ligne
        return nl2br($text);
    }

    // ──────────────────────────────────────────────
    //  TRAITEMENT — SOUMISSION COMMENTAIRE (FRONT)
    // ──────────────────────────────────────────────

    private function processCommentSubmission(): void
    {
        if (!$this->validateAltchaPayload($_POST['altcha'] ?? '')) {
            $this->setFlash('error', $this->t('flash_altcha_invalid'));
            $this->redirectToPage();
            return;
        }

        // CSRF
        if (!$this->validateCsrf($_POST['csrf_token'] ?? '')) {
            $this->setFlash('error', $this->t('flash_csrf_error'));
            $this->redirectToPage();
            return;
        }

        $pageKey = $this->cleanKey($_POST['page_key'] ?? '');

        if (!$this->isCommentsEnabled($pageKey)) {
            $this->setFlash('error', $this->t('flash_comments_disabled'));
            $this->redirectToPage();
            return;
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        if ($this->isRateLimited($ip)) {
            $mins = ceil($this->getIntSetting('rateLimitSeconds', 300) / 60);
            $this->setFlash('error', $this->t('flash_rate_limited', ['minutes' => $mins]));
            $this->redirectToPage();
            return;
        }

        $author  = trim($_POST['comment_author']  ?? '');
        $content = trim($_POST['comment_content'] ?? '');
        $emailInput = $this->normalizeEmail((string) ($_POST['comment_email'] ?? ''));
        $notifyOptIn = !empty($_POST['comment_notify']);
        $email = $notifyOptIn ? $emailInput : '';
        $notifyStored = ($notifyOptIn && $email !== '') ? 1 : 0;

        if (empty($author) || empty($content)) {
            $this->setFlash('error', $this->t('flash_author_content_required'));
            $this->redirectToPage();
            return;
        }

        if ($this->safeLength($author) > 100) {
            $this->setFlash('error', $this->t('flash_author_too_long'));
            $this->redirectToPage();
            return;
        }

        $minLen = $this->getIntSetting('minCommentLength', 10);
        $maxLen = $this->getIntSetting('maxCommentLength', 1000);

        if ($this->safeLength($content) < $minLen) {
            $this->setFlash('error', $this->t('flash_comment_too_short', ['min' => $minLen]));
            $this->redirectToPage();
            return;
        }

        if ($this->safeLength($content) > $maxLen) {
            $this->setFlash('error', $this->t('flash_comment_too_long', ['max' => $maxLen]));
            $this->redirectToPage();
            return;
        }

        $requireApproval = $this->getBoolSetting('requireApproval', true);
        $status          = $requireApproval ? 'pending' : 'approved';

        $comment = [
            'id'        => uniqid('c', true),
            'author'    => $author,
            'email'     => $email,
            'notify'    => $notifyStored,
            'content'   => $content,
            'date'      => date('Y-m-d H:i:s'),
            'timestamp' => time(),
            'ip_hash'   => md5($ip),
        ];

        // Sous verrou : deux soumissions simultanees ne s'ecrasent pas.
        // Retourne la liste avant ajout (abonnes a prevenir si publication directe).
        $listBefore = $this->withPageLock($pageKey, function () use ($pageKey, $status, $comment) {
            $list   = $this->loadComments($pageKey, $status);
            $before = $list;
            $list[] = $comment;
            $this->saveComments($pageKey, $list, $status);
            return $before;
        });

        $this->notifyAdminOfNewComment($pageKey, $comment, $requireApproval);

        // Sans moderation, le commentaire est publie tout de suite : les abonnes
        // sont prevenus maintenant (avec moderation, ils le sont a l'approbation).
        if (!$requireApproval && is_array($listBefore)) {
            $this->notifyPreviousCommenters($pageKey, $comment, $listBefore);
        }

        $msg = $requireApproval
            ? $this->t('flash_comment_pending')
            : $this->t('flash_comment_published');

        $this->setFlash('success', $msg);
        $this->redirectToPage();
    }

    private function redirectToPage(): void
    {
        $rawUrl = (string) ($_POST['page_url'] ?? '');
        $safeUrl = $this->safeFrontRedirectUrl($rawUrl);
        header('Location: ' . $safeUrl . '#comments');
        exit;
    }

    private function safeFrontRedirectUrl(string $rawUrl): string
    {
        $fallback = defined('HTML_PATH_ROOT') ? HTML_PATH_ROOT : '/';
        $rawUrl = trim(str_replace(["\r", "\n"], '', $rawUrl));
        if ($rawUrl === '') {
            return $fallback;
        }

        $parts = @parse_url($rawUrl);
        if ($parts === false) {
            return $fallback;
        }

        $query = isset($parts['query']) && $parts['query'] !== ''
            ? '?' . $parts['query']
            : '';

        if (isset($parts['scheme'])) {
            $scheme = strtolower((string) $parts['scheme']);
            if (!in_array($scheme, ['http', 'https'], true)) {
                return $fallback;
            }

            $targetHost = strtolower((string) ($parts['host'] ?? ''));
            $currentHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
            if ($targetHost === '' || $currentHost === '' || $targetHost !== $currentHost) {
                return $fallback;
            }

            $path = (string) ($parts['path'] ?? '/');
            if ($path === '' || $path[0] !== '/') {
                $path = '/';
            }

            return $path . $query;
        }

        if (isset($parts['host'])) {
            return $fallback;
        }

        $path = (string) ($parts['path'] ?? '');
        if ($path === '' || $path[0] !== '/') {
            return $fallback;
        }

        return $path . $query;
    }

    private function altchaHashAlgo(string $altchaAlgorithm): string
    {
        $map = ['SHA-256' => 'sha256', 'SHA-384' => 'sha384', 'SHA-512' => 'sha512'];
        return $map[$altchaAlgorithm] ?? 'sha256';
    }

    /** Textes du widget ALTCHA (cle widget => cle de traduction), passes via son attribut strings. */
    private const ALTCHA_WIDGET_STRINGS = [
        'ariaLinkLabel' => 'altcha_aria_link_label',
        'enterCode' => 'altcha_enter_code',
        'enterCodeAria' => 'altcha_enter_code_aria',
        'error' => 'altcha_error',
        'expired' => 'altcha_expired',
        'getAudioChallenge' => 'altcha_get_audio_challenge',
        'label' => 'altcha_label',
        'loading' => 'altcha_loading',
        'reload' => 'altcha_reload',
        'verify' => 'altcha_verify',
        'verificationRequired' => 'altcha_verification_required',
        'verified' => 'altcha_verified',
        'verifying' => 'altcha_verifying',
        'waitAlert' => 'altcha_wait_alert',
    ];

    /** JSON des textes traduits du widget ALTCHA (attribut strings), sans modifier le script fourni. */
    public function altchaStringsJson(): string
    {
        $strings = [];
        foreach (self::ALTCHA_WIDGET_STRINGS as $widgetKey => $translationKey) {
            $strings[$widgetKey] = $this->t($translationKey);
        }
        $json = json_encode($strings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '{}';
    }

    private function outputAltchaChallenge(): void
    {
        $secret    = $this->getAltchaSecret();
        $algorithm = $this->getStringSetting('altchaAlgorithm', 'SHA-256');
        if (!in_array($algorithm, ['SHA-256', 'SHA-384', 'SHA-512'], true)) {
            $algorithm = 'SHA-256';
        }
        $phpAlgo   = $this->altchaHashAlgo($algorithm);
        $maxNumber = 100000;
        $number    = random_int(1, $maxNumber);
        // Le parametre expires fait partie du sel : il est donc couvert par le
        // challenge et la signature HMAC, et ne peut pas etre modifie.
        $salt      = bin2hex(random_bytes(12)) . '?expires=' . (time() + self::ALTCHA_CHALLENGE_TTL);
        $challenge = hash($phpAlgo, $salt . $number);
        $signature = hash_hmac($phpAlgo, $challenge, $secret);

        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'algorithm' => $algorithm,
            'challenge' => $challenge,
            'salt'      => $salt,
            'signature' => $signature,
            'maxnumber' => $maxNumber,
        ]);
    }

    private function validateAltchaPayload(string $payload): bool
    {
        if ($payload === '') {
            return false;
        }

        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            $decoded = json_decode($this->decodeBase64Url($payload), true);
            if (!is_array($decoded)) {
                return false;
            }
        }

        $algorithm = strtoupper((string) ($decoded['algorithm'] ?? ''));
        $challenge = (string) ($decoded['challenge'] ?? '');
        $salt      = (string) ($decoded['salt'] ?? '');
        $signature = (string) ($decoded['signature'] ?? '');
        $number    = isset($decoded['number']) ? (int) $decoded['number'] : 0;

        if (
            !in_array($algorithm, ['SHA-256', 'SHA-384', 'SHA-512'], true)
            || $challenge === ''
            || $salt === ''
            || $signature === ''
            || $number < 1
            || $number > 100000
        ) {
            return false;
        }

        $expires = $this->altchaSaltExpiry($salt);
        if ($expires === null || $expires < time()) {
            return false;
        }

        $phpAlgo             = $this->altchaHashAlgo($algorithm);
        $secret              = $this->getAltchaSecret();
        $expectedChallenge   = hash($phpAlgo, $salt . $number);
        $expectedSignature   = hash_hmac($phpAlgo, $challenge, $secret);

        if (
            !hash_equals($expectedChallenge, $challenge)
            || !hash_equals($expectedSignature, $signature)
        ) {
            return false;
        }

        // Usage unique : une solution deja acceptee est refusee.
        return $this->consumeAltchaChallenge($signature, $expires);
    }

    /**
     * Extrait le timestamp "expires" du sel (format ALTCHA : "<sel>?expires=<ts>").
     * Retourne null si absent ou invalide.
     */
    private function altchaSaltExpiry(string $salt): ?int
    {
        $pos = strpos($salt, '?');
        if ($pos === false) {
            return null;
        }

        $params = [];
        parse_str(substr($salt, $pos + 1), $params);
        $expires = $params['expires'] ?? null;
        if (!is_string($expires) || !ctype_digit($expires)) {
            return null;
        }

        return (int) $expires;
    }

    /**
     * Enregistre un challenge comme utilise (verrou exclusif sur le fichier).
     * Retourne false si le challenge a deja ete consomme.
     */
    private function consumeAltchaChallenge(string $signature, int $expires): bool
    {
        $file = $this->commentsBasePath() . 'altcha-used.json';
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            // Sans stockage, impossible de garantir l'usage unique : on refuse.
            return false;
        }

        $accepted = false;
        if (flock($handle, LOCK_EX)) {
            $raw  = stream_get_contents($handle);
            $used = json_decode(is_string($raw) ? $raw : '', true);
            if (!is_array($used)) {
                $used = [];
            }

            // Purge des challenges expires (ils seraient refuses de toute facon).
            $now = time();
            foreach ($used as $key => $exp) {
                if ((int) $exp < $now) {
                    unset($used[$key]);
                }
            }

            $key = hash('sha256', $signature);
            if (!isset($used[$key])) {
                $used[$key] = $expires;
                $accepted = true;
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($used));
            fflush($handle);
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return $accepted;
    }

    private function decodeBase64Url(string $payload): string
    {
        $normalized = strtr($payload, '-_', '+/');
        $padding = strlen($normalized) % 4;
        if ($padding > 0) {
            $normalized .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode($normalized, true);
        return $decoded === false ? '' : $decoded;
    }

    // ──────────────────────────────────────────────
    //  VÉRIFICATION DE VERSION
    // ──────────────────────────────────────────────

    private function getLocalVersion(): string
    {
        $file = __DIR__ . DS . 'VERSION';
        if (!file_exists($file)) {
            return '0.0.0';
        }
        return trim((string) file_get_contents($file));
    }

    private function fetchRemoteVersion(): string
    {
        $cacheFile = $this->commentsBasePath() . 'version-cache.json';
        $cacheTtl  = 86400; // 24h

        if (file_exists($cacheFile)) {
            $cache = json_decode((string) file_get_contents($cacheFile), true);
            if (
                is_array($cache)
                && isset($cache['version'], $cache['checked_at'])
                && (time() - (int) $cache['checked_at']) < $cacheTtl
            ) {
                return (string) $cache['version'];
            }
        }

        $url = 'https://raw.githubusercontent.com/GreenEffect/bludit-plugin-comments/main/VERSION';
        $ctx = stream_context_create([
            'http' => [
                'timeout'         => 5,
                'user_agent'      => 'bl-plugin-comments-update-check/1.0',
                'follow_location' => 1,
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);

        $remote = @file_get_contents($url, false, $ctx);
        if ($remote === false || trim($remote) === '') {
            return '';
        }

        $version = trim($remote);
        $this->writeJsonFile($cacheFile, ['version' => $version, 'checked_at' => time()], 0);

        return $version;
    }

    private function isNewerVersion(string $remote, string $local): bool
    {
        if ($remote === '' || $local === '') {
            return false;
        }
        return version_compare($remote, $local, '>');
    }

    /**
     * Appelée dans init() à chaque requête.
     * Migre la clé legacy depuis altcha-secret.txt vers dbFields une seule fois,
     * puis génère une nouvelle clé si aucune n'existe encore.
     * Sans ce déclenchement précoce, la migration dépendrait du widget JS.
     */
    private function migrateAltchaSecret(): void
    {
        // Déjà persisté en base → rien à faire.
        $db = $this->loadPluginDbFromDisk();
        if (!empty($db['altchaSecret'])) {
            return;
        }

        // Migration legacy: clé précédemment stockée dans un fichier texte exposable via URL.
        $legacyFile = $this->commentsBasePath() . 'altcha-secret.txt';
        if (file_exists($legacyFile)) {
            $legacySecret = trim((string) file_get_contents($legacyFile));
            if ($legacySecret !== '') {
                $this->persistPluginDbField('altchaSecret', $legacySecret);
                @unlink($legacyFile);
                return;
            }
        }

        // Première installation : génère et persiste une nouvelle clé.
        $this->persistPluginDbField('altchaSecret', bin2hex(random_bytes(32)));
    }

    private function getAltchaSecret(): string
    {
        $db = $this->loadPluginDbFromDisk();
        if (!empty($db['altchaSecret'])) {
            return trim((string) $db['altchaSecret']);
        }

        // Filet de sécurité : génère une clé temporaire en mémoire si la migration
        // n'a pas encore eu lieu (ne devrait pas arriver en temps normal).
        return bin2hex(random_bytes(32));
    }

    private function collectSmtpSettingsFromRequest(): array
    {
        $smtpEnabled = array_key_exists('smtpEnabled', $_POST)
            ? !empty($_POST['smtpEnabled'])
            : (bool) $this->getValue('smtpEnabled');

        $smtpAuth = array_key_exists('smtpAuth', $_POST)
            ? !empty($_POST['smtpAuth'])
            : (bool) $this->getValue('smtpAuth');

        $smtp = [
            'enabled'    => $smtpEnabled,
            // $_POST est brut ; les valeurs stockees sont decodees (getValue(..., false)).
            'host'       => trim((string) ($_POST['smtpHost'] ?? $this->getValue('smtpHost', false))),
            'port'       => max(1, (int) ($_POST['smtpPort'] ?? $this->getValue('smtpPort'))),
            'encryption' => (string) ($_POST['smtpEncryption'] ?? $this->getValue('smtpEncryption')),
            'auth'       => $smtpAuth,
            'username'   => (string) ($_POST['smtpUsername'] ?? $this->getValue('smtpUsername', false)),
            'password'   => (string) ($_POST['smtpPassword'] ?? $this->getValue('smtpPassword', false)),
            'fromEmail'  => $this->normalizeEmail((string) ($_POST['smtpFromEmail'] ?? $this->getValue('smtpFromEmail', false))),
            'fromName'   => trim((string) ($_POST['smtpFromName'] ?? $this->getValue('smtpFromName', false))),
        ];

        if (!in_array($smtp['encryption'], ['none', 'tls', 'ssl'], true)) {
            $smtp['encryption'] = 'tls';
        }

        return $smtp;
    }

    /**
     * Lit les parametres SMTP directement depuis db.php sur le disque.
     *
     * getValue() lit $this->db, qui n'est rempli par Bludit QU'APRES init().
     * Or processAdminAction() est appele depuis init() donc $this->db est encore vide.
     * On lit le fichier JSON directement pour contourner ce probleme.
     */
    /**
     * Bludit stocke les champs de configuration echappes en HTML
     * (Plugin::post() applique Sanitize::html). Les valeurs texte doivent
     * etre decodees avant usage brut (identifiants SMTP, en-tetes mail).
     */
    private function decodeStoredValue(string $value): string
    {
        if (class_exists('Sanitize') && method_exists('Sanitize', 'htmlDecode')) {
            return (string) Sanitize::htmlDecode($value);
        }
        $flags = defined('ENT_HTML5') ? (ENT_COMPAT | ENT_HTML5) : ENT_COMPAT;
        return htmlspecialchars_decode($value, $flags);
    }

    private function getSmtpSettingsFromConfig(): array
    {
        $db = $this->loadPluginDbFromDisk();
        foreach (['smtpHost', 'smtpUsername', 'smtpPassword', 'smtpFromEmail', 'smtpFromName'] as $field) {
            if (isset($db[$field])) {
                $db[$field] = $this->decodeStoredValue((string) $db[$field]);
            }
        }

        $smtpEncryption = isset($db['smtpEncryption']) ? (string) $db['smtpEncryption'] : 'tls';
        if (!in_array($smtpEncryption, ['none', 'tls', 'ssl'], true)) {
            $smtpEncryption = 'tls';
        }

        return [
            'enabled'    => !empty($db['smtpEnabled']),
            'host'       => isset($db['smtpHost']) ? trim((string) $db['smtpHost']) : '',
            'port'       => isset($db['smtpPort']) ? max(1, (int) $db['smtpPort']) : 587,
            'encryption' => $smtpEncryption,
            'auth'       => !empty($db['smtpAuth']),
            'username'   => isset($db['smtpUsername']) ? (string) $db['smtpUsername'] : '',
            'password'   => isset($db['smtpPassword']) ? (string) $db['smtpPassword'] : '',
            'fromEmail'  => $this->normalizeEmail(isset($db['smtpFromEmail']) ? (string) $db['smtpFromEmail'] : ''),
            'fromName'   => isset($db['smtpFromName']) ? trim((string) $db['smtpFromName']) : '',
        ];
    }

    private function canSendSmtpNotification(array $smtp): bool
    {
        if (empty($smtp['enabled'])) {
            return false;
        }

        if (empty($smtp['host']) || empty($smtp['port']) || empty($smtp['fromEmail'])) {
            return false;
        }

        if (!empty($smtp['auth']) && (empty($smtp['username']) || empty($smtp['password']))) {
            return false;
        }

        return true;
    }

    private function encodeHeaderValue(string $value): string
    {
        $clean = str_replace(["\r", "\n"], '', $value);
        if ($clean === '') {
            return '';
        }

        if (function_exists('mb_encode_mimeheader')) {
            return mb_encode_mimeheader($clean, 'UTF-8', 'B', "\r\n");
        }

        return '=?UTF-8?B?' . base64_encode($clean) . '?=';
    }

    /**
     * Ouvre une session SMTP prete a l'emploi : connexion, EHLO, STARTTLS
     * eventuel, authentification. Utilisee par l'envoi et par le test SMTP.
     * En cas d'echec, $errorDetail contient la reponse du serveur (ou une
     * description) et le socket est ferme.
     */
    private function smtpConnect(array $smtp, &$socket, &$errorDetail): bool
    {
        $socket = null;
        $errorDetail = '';

        $remoteHost = $smtp['encryption'] === 'ssl'
            ? 'ssl://' . $smtp['host']
            : $smtp['host'];

        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            $remoteHost . ':' . (int) $smtp['port'],
            $errno,
            $errstr,
            10,
            STREAM_CLIENT_CONNECT
        );

        if ($stream === false) {
            $errorDetail = trim($errstr) !== '' ? $errstr : ('Error ' . $errno);
            return false;
        }

        stream_set_timeout($stream, 10);

        $fail = function (string $raw, string $fallback) use ($stream, &$errorDetail): bool {
            $errorDetail = $raw !== '' ? $raw : $fallback;
            if (is_resource($stream)) {
                fclose($stream);
            }
            return false;
        };

        $greeting = $this->smtpReadResponse($stream);
        if ($greeting['code'] !== 220) {
            return $fail($greeting['raw'], 'Invalid SMTP greeting');
        }

        $helo = $this->smtpSendCommand($stream, 'EHLO localhost', [250]);
        if (!$helo['ok']) {
            return $fail($helo['raw'], 'EHLO failed');
        }

        if ($smtp['encryption'] === 'tls') {
            $startTls = $this->smtpSendCommand($stream, 'STARTTLS', [220]);
            if (!$startTls['ok']) {
                return $fail($startTls['raw'], 'STARTTLS failed');
            }

            $crypto = @stream_socket_enable_crypto(
                $stream,
                true,
                defined('STREAM_CRYPTO_METHOD_TLS_CLIENT')
                    ? STREAM_CRYPTO_METHOD_TLS_CLIENT
                    : STREAM_CRYPTO_METHOD_SSLv23_CLIENT
            );
            if (!$crypto) {
                return $fail('', 'TLS negotiation failed');
            }

            $heloAfterTls = $this->smtpSendCommand($stream, 'EHLO localhost', [250]);
            if (!$heloAfterTls['ok']) {
                return $fail($heloAfterTls['raw'], 'EHLO after TLS failed');
            }
        }

        if (!empty($smtp['auth'])) {
            $authCmd = $this->smtpSendCommand($stream, 'AUTH LOGIN', [334]);
            if (!$authCmd['ok']) {
                return $fail($authCmd['raw'], 'AUTH LOGIN failed');
            }

            $authUser = $this->smtpSendCommand($stream, base64_encode((string) $smtp['username']), [334]);
            if (!$authUser['ok']) {
                return $fail($authUser['raw'], 'SMTP username rejected');
            }

            $authPass = $this->smtpSendCommand($stream, base64_encode((string) $smtp['password']), [235]);
            if (!$authPass['ok']) {
                return $fail($authPass['raw'], 'SMTP password rejected');
            }
        }

        $socket = $stream;
        return true;
    }

    private function sendSmtpMail(array $smtp, string $toEmail, string $subject, string $body, ?string &$debug = null, array $extraHeaders = []): bool
    {
        $debug = '';
        $recipient = $this->normalizeEmail($toEmail);
        if ($recipient === '') {
            $debug = 'Invalid recipient email.';
            return false;
        }

        $socket = null;
        $errorDetail = '';
        if (!$this->smtpConnect($smtp, $socket, $errorDetail)) {
            $debug = 'SMTP connect failed: ' . $errorDetail;
            return false;
        }

        if (!is_resource($socket)) {
            $debug = 'SMTP connect returned no socket resource.';
            return false;
        }

        $mailFrom = $this->smtpSendCommand($socket, 'MAIL FROM:<' . $smtp['fromEmail'] . '>', [250]);
        if (!$mailFrom['ok']) {
            $debug = 'MAIL FROM rejected: ' . ($mailFrom['raw'] !== '' ? $mailFrom['raw'] : 'Unknown SMTP error');
            fclose($socket);
            return false;
        }

        $rcptTo = $this->smtpSendCommand($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
        if (!$rcptTo['ok']) {
            $debug = 'RCPT TO rejected: ' . ($rcptTo['raw'] !== '' ? $rcptTo['raw'] : 'Unknown SMTP error');
            fclose($socket);
            return false;
        }

        $dataStart = $this->smtpSendCommand($socket, 'DATA', [354]);
        if (!$dataStart['ok']) {
            $debug = 'DATA command rejected: ' . ($dataStart['raw'] !== '' ? $dataStart['raw'] : 'Unknown SMTP error');
            fclose($socket);
            return false;
        }

        $fromName = trim((string) ($smtp['fromName'] ?? ''));
        $fromHeader = $smtp['fromEmail'];
        if ($fromName !== '') {
            $fromHeader = $this->encodeHeaderValue($fromName) . ' <' . $smtp['fromEmail'] . '>';
        }

        $subjectHeader = $this->encodeHeaderValue($subject);
        $headers = [
            'Date: ' . date('r'),
            'From: ' . $fromHeader,
            'To: <' . $recipient . '>',
            'Subject: ' . $subjectHeader,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];
        foreach ($extraHeaders as $name => $value) {
            // Valeurs generees par le plugin ; retours a la ligne retires par precaution.
            $headers[] = $name . ': ' . str_replace(["\r", "\n"], '', (string) $value);
        }

        $bodyNormalized = str_replace(["\r\n", "\r"], "\n", $body);
        $bodyNormalized = str_replace("\n", "\r\n", $bodyNormalized);
        $bodyNormalized = preg_replace('/(^|\r\n)\./', '$1..', $bodyNormalized);

        $payload = implode("\r\n", $headers) . "\r\n\r\n" . $bodyNormalized . "\r\n.\r\n";
        fwrite($socket, $payload);

        $dataEnd = $this->smtpReadResponse($socket);
        $this->smtpSendCommand($socket, 'QUIT', [221, 250]);
        fclose($socket);

        $ok = in_array($dataEnd['code'], [250], true);
        $debug = $ok
            ? 'SMTP accepted message.'
            : ('SMTP message rejected: ' . ($dataEnd['raw'] !== '' ? $dataEnd['raw'] : ('Code ' . $dataEnd['code'])));

        return $ok;
    }

    private function notifyPreviousCommenters(string $pageKey, array $newComment, array $approvedBefore): void
    {
        $smtp = $this->getSmtpSettingsFromConfig();

        if (!$this->canSendSmtpNotification($smtp)) {
            return;
        }

        $newCommentEmail = $this->normalizeEmail((string) ($newComment['email'] ?? ''));
        $recipients = [];

        foreach ($approvedBefore as $existing) {
            $email = $this->normalizeEmail((string) ($existing['email'] ?? ''));
            if ($email === '') {
                continue;
            }
            if (empty($existing['notify'])) {
                continue;
            }
            $recipients[$email] = true;
        }

        // L'auteur du nouveau commentaire n'est pas notifie de son propre message
        // (y compris s'il etait deja abonne via un commentaire precedent).
        if ($newCommentEmail !== '') {
            unset($recipients[$newCommentEmail]);
        }

        if (empty($recipients)) {
            return;
        }

        $allPages = $this->getBluditPages();
        $bluditPage = $this->findBluditPageByStorageKey($pageKey, $allPages);
        $pageTitle = isset($bluditPage['title']) ? (string) $bluditPage['title'] : (string) $pageKey;
        $author = trim((string) ($newComment['author'] ?? ''));
        $content = $this->notificationExcerpt((string) ($newComment['content'] ?? ''));

        $subject = $this->t('notification_new_comment_subject', ['page' => $pageTitle]);
        $body = $this->t('notification_new_comment_body', [
            'page' => $pageTitle,
            'author' => $author !== '' ? $author : $this->t('notification_author_fallback'),
            'content' => $content,
        ]);

        foreach (array_keys($recipients) as $recipientEmail) {
            $personalBody = $body;
            $extraHeaders = [];
            $unsubscribeUrl = $this->buildUnsubscribeUrl($pageKey, $recipientEmail);
            if ($unsubscribeUrl !== '') {
                $personalBody .= "\n\n-- \n" . $this->t('notification_unsubscribe_line', ['url' => $unsubscribeUrl]);
                // Bouton « Se desabonner » natif des messageries (RFC 2369 / RFC 8058).
                $extraHeaders = [
                    'List-Unsubscribe'      => '<' . $unsubscribeUrl . '>',
                    'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
                ];
            }
            $recipientDebug = '';
            if (!$this->sendSmtpMail($smtp, $recipientEmail, $subject, $personalBody, $recipientDebug, $extraHeaders)) {
                $this->logNotificationFailure('subscriber', $recipientDebug);
            }
        }
    }

    // ──────────────────────────────────────────────
    //  DÉSABONNEMENT DES NOTIFICATIONS
    // ──────────────────────────────────────────────

    /**
     * Cle dediee aux liens de desabonnement, derivee du secret ALTCHA persiste.
     * Vide si aucun secret n'est enregistre (lien alors non propose).
     */
    private function unsubscribeKey(): string
    {
        $db = $this->loadPluginDbFromDisk();
        $secret = trim((string) ($db['altchaSecret'] ?? ''));
        return $secret === '' ? '' : hash_hmac('sha256', 'bl-plugin-comments/unsubscribe', $secret);
    }

    /** Jeton d'un abonnement (page + e-mail) : l'adresse n'apparait pas dans le lien. */
    private function unsubscribeToken(string $key, string $pageKey, string $email): string
    {
        return hash_hmac('sha256', $pageKey . '|' . $email, $key);
    }

    /** Lien absolu, base sur l'adresse du site configuree dans Bludit (jamais l'en-tete Host). */
    private function buildUnsubscribeUrl(string $pageKey, string $email): string
    {
        $key = $this->unsubscribeKey();
        if ($key === '' || !defined('DOMAIN_BASE')) {
            return '';
        }
        return DOMAIN_BASE . '?blc_unsubscribe=' . rawurlencode($pageKey)
            . '&t=' . $this->unsubscribeToken($key, $pageKey, $this->normalizeEmail($email));
    }

    /**
     * Adresse abonnee de la page correspondant au jeton, ou '' si aucune
     * (lien invalide, ou abonnement deja arrete).
     */
    private function findSubscribedEmailByToken(string $pageKey, string $token): string
    {
        $key = $this->unsubscribeKey();
        if ($key === '' || !preg_match('/^[0-9a-f]{64}$/', $token)) {
            return '';
        }
        foreach (['approved', 'pending'] as $status) {
            foreach ($this->loadComments($pageKey, $status) as $c) {
                $email = $this->normalizeEmail((string) ($c['email'] ?? ''));
                if ($email !== '' && !empty($c['notify'])
                    && hash_equals($this->unsubscribeToken($key, $pageKey, $email), $token)) {
                    return $email;
                }
            }
        }
        return '';
    }

    /** Arrete l'abonnement de cette adresse sur la page (commentaires publies et en attente). */
    private function disableNotifyForEmail(string $pageKey, string $email): void
    {
        $this->withPageLock($pageKey, function () use ($pageKey, $email) {
            foreach (['approved', 'pending'] as $status) {
                $comments = $this->loadComments($pageKey, $status);
                $changed  = false;
                foreach ($comments as $i => $c) {
                    if (!empty($c['notify']) && $this->normalizeEmail((string) ($c['email'] ?? '')) === $email) {
                        $comments[$i]['notify'] = 0;
                        $changed = true;
                    }
                }
                if ($changed) {
                    $this->saveComments($pageKey, $comments, $status);
                }
            }
        });
    }

    /**
     * GET : page de confirmation (les filtres des messageries ouvrent les liens
     * automatiquement, un simple clic ne doit donc pas desabonner).
     * POST : desabonnement, depuis le bouton de confirmation ou le bouton
     * natif de la messagerie (List-Unsubscribe=One-Click, RFC 8058).
     */
    private function handleUnsubscribeRequest(): void
    {
        $pageKey = $this->cleanKey((string) $_GET['blc_unsubscribe']);
        $token   = (string) ($_GET['t'] ?? '');
        $email   = '';
        // Ne jamais creer de dossier pour une cle inconnue.
        if ($pageKey !== '' && is_dir($this->pageDir($pageKey))) {
            $email = $this->findSubscribedEmailByToken($pageKey, $token);
        }

        $bluditPage = $this->findBluditPageByStorageKey($pageKey, $this->getBluditPages());
        $pageTitle  = isset($bluditPage['title']) ? (string) $bluditPage['title'] : $pageKey;

        if ($email === '') {
            http_response_code(404);
            $this->renderUnsubscribePage('invalid', $pageTitle);
            return;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $this->disableNotifyForEmail($pageKey, $email);
            $this->renderUnsubscribePage('done', $pageTitle);
            return;
        }

        $this->renderUnsubscribePage('confirm', $pageTitle);
    }

    private function renderUnsubscribePage(string $state, string $pageTitle): void
    {
        $e = function (string $v): string {
            return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        };
        $titles = ['confirm' => 'unsubscribe_confirm_title', 'done' => 'unsubscribe_success_title', 'invalid' => 'unsubscribe_invalid_title'];
        $bodies = ['confirm' => 'unsubscribe_confirm_body', 'done' => 'unsubscribe_success_body', 'invalid' => 'unsubscribe_invalid_body'];
        $title  = $this->t($titles[$state]);
        $body   = $this->t($bodies[$state], ['page' => $pageTitle]);
        $home   = defined('DOMAIN_BASE') ? DOMAIN_BASE : '/';
        $lang   = substr($this->currentLocale(), 0, 2);

        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');

        echo '<!DOCTYPE html><html lang="' . $e($lang) . '"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . $e($title) . '</title>'
            . '<style>body{font-family:system-ui,sans-serif;max-width:34rem;margin:4rem auto;padding:0 1rem;color:#1f2937;line-height:1.5;text-align:center}'
            . 'button{font:inherit;padding:.6rem 1.2rem;border:0;border-radius:6px;background:#4f6ef7;color:#fff;cursor:pointer}a{color:#4f6ef7}</style>'
            . '</head><body><h1>' . $e($title) . '</h1><p>' . $e($body) . '</p>';
        if ($state === 'confirm') {
            // Envoi vers la meme URL (page + jeton dans la query string).
            echo '<form method="post"><button type="submit">' . $e($this->t('unsubscribe_confirm_button')) . '</button></form>';
        }
        echo '<p><a href="' . $e($home) . '">' . $e($this->t('unsubscribe_back_link')) . '</a></p></body></html>';
    }

    /** Extrait d'un commentaire pour les e-mails : espaces normalises, 220 caracteres max. */
    private function notificationExcerpt(string $content): string
    {
        $content = trim($content);
        // preg_replace renvoie null sur un UTF-8 invalide : on garde alors le texte brut.
        $content = preg_replace('/\s+/u', ' ', $content) ?? $content;
        if ($this->safeLength($content) > 220) {
            $content = rtrim($this->safeSubstr($content, 0, 217)) . '...';
        }
        return $content;
    }

    /**
     * Previent l'administrateur (adresse du reglage adminNotifyEmail) d'un nouveau
     * commentaire, en attente ou publie. Reglages lus sur le disque : appele depuis
     * init(), ou $this->db n'est pas encore fiable (comme pour le SMTP).
     */
    private function notifyAdminOfNewComment(string $pageKey, array $comment, bool $pending): void
    {
        $db = $this->loadPluginDbFromDisk();
        $recipient = $this->normalizeEmail($this->decodeStoredValue((string) ($db['adminNotifyEmail'] ?? '')));
        if ($recipient === '') {
            return;
        }

        $smtp = $this->getSmtpSettingsFromConfig();
        if (!$this->canSendSmtpNotification($smtp)) {
            return;
        }

        $bluditPage = $this->findBluditPageByStorageKey($pageKey, $this->getBluditPages());
        $pageTitle  = isset($bluditPage['title']) ? (string) $bluditPage['title'] : $pageKey;
        $author     = trim((string) ($comment['author'] ?? ''));
        $status     = $pending
            ? $this->t('notification_admin_status_pending')
            : $this->t('notification_admin_status_published');
        // URL absolue issue de l'adresse du site configuree dans Bludit
        // (jamais de l'en-tete Host de la requete, falsifiable par le visiteur).
        $moderationUrl = (defined('DOMAIN_ADMIN') ? DOMAIN_ADMIN : HTML_PATH_ADMIN_ROOT)
            . 'configure-plugin/' . $this->className();

        $subject = $this->t('notification_admin_subject', ['page' => $pageTitle, 'status' => $status]);
        $body = $this->t('notification_admin_body', [
            'page'    => $pageTitle,
            'status'  => $status,
            'author'  => $author !== '' ? $author : $this->t('notification_author_fallback'),
            'content' => $this->notificationExcerpt((string) ($comment['content'] ?? '')),
            'url'     => $moderationUrl,
        ]);

        $debug = '';
        if (!$this->sendSmtpMail($smtp, $recipient, $subject, $body, $debug)) {
            $this->logNotificationFailure('administrator', $debug);
        }
    }

    /**
     * Trace un echec d'envoi dans le journal PHP du serveur, sans l'adresse du
     * destinataire (donnee personnelle) : type d'alerte et reponse SMTP seulement.
     */
    private function logNotificationFailure(string $kind, string $debug): void
    {
        $detail = preg_replace('/\s+/', ' ', trim($debug)) ?? '';
        error_log('bl-plugin-comments: ' . $kind . ' notification email not sent: '
            . ($detail !== '' ? $detail : 'unknown SMTP error'));
    }

    private function smtpReadResponse($socket): array
    {
        $raw = '';
        $code = 0;

        while (($line = fgets($socket, 515)) !== false) {
            $raw .= $line;

            if (preg_match('/^(\d{3})([ \-])/', $line, $m)) {
                $code = (int) $m[1];
                if ($m[2] === ' ') {
                    break;
                }
            }

            if (strlen($raw) > 8192) {
                break;
            }
        }

        return ['code' => $code, 'raw' => trim($raw)];
    }

    private function smtpSendCommand($socket, string $command, array $expectedCodes): array
    {
        fwrite($socket, $command . "\r\n");
        $response = $this->smtpReadResponse($socket);

        return [
            'ok' => in_array($response['code'], $expectedCodes, true),
            'code' => $response['code'],
            'raw' => $response['raw'],
        ];
    }

    private function testSmtpConnection(array $smtp): array
    {
        if (empty($smtp['enabled'])) {
            return ['ok' => false, 'message' => $this->t('smtp_test_disabled')];
        }

        if ($smtp['host'] === '') {
            return ['ok' => false, 'message' => $this->t('smtp_test_missing_host')];
        }

        if ((int) $smtp['port'] <= 0) {
            return ['ok' => false, 'message' => $this->t('smtp_test_missing_port')];
        }

        if (!empty($smtp['auth']) && trim((string) $smtp['username']) === '') {
            return ['ok' => false, 'message' => $this->t('smtp_test_missing_username')];
        }

        if (!empty($smtp['auth']) && (string) $smtp['password'] === '') {
            return ['ok' => false, 'message' => $this->t('smtp_test_missing_password')];
        }

        $socket = null;
        $errorDetail = '';
        if (!$this->smtpConnect($smtp, $socket, $errorDetail)) {
            return [
                'ok' => false,
                'message' => $this->t('smtp_test_connection_failed', ['detail' => $errorDetail]),
            ];
        }

        $this->smtpSendCommand($socket, 'QUIT', [221, 250]);
        fclose($socket);

        return ['ok' => true, 'message' => $this->t('smtp_test_success')];
    }

    // ──────────────────────────────────────────────
    //  TRAITEMENT — ACTIONS ADMIN
    // ──────────────────────────────────────────────

    private function processAdminAction(): void
    {
        $action    = $_POST['bl_comment_action'] ?? '';
        $pageKey   = $this->cleanKey($_POST['page_key']    ?? '');
        $commentId = $_POST['comment_id'] ?? '';

        switch ($action) {
            case 'approve':
                // Deplacement pending -> approved sous verrou ; l'envoi des
                // notifications (lent) se fait apres liberation du verrou.
                [$publishedComment, $approvedBefore] = $this->withPageLock($pageKey, function () use ($pageKey, $commentId) {
                    $pending  = $this->loadComments($pageKey, 'pending');
                    $approved = $this->loadComments($pageKey, 'approved');
                    $approvedBefore = $approved;
                    $publishedComment = null;
                    foreach ($pending as $i => $c) {
                        if ($c['id'] === $commentId) {
                            $publishedComment = $c;
                            $approved[] = $c;
                            unset($pending[$i]);
                            break;
                        }
                    }
                    if (is_array($publishedComment)) {
                        $this->saveComments($pageKey, $pending, 'pending');
                        $this->saveComments($pageKey, $approved, 'approved');
                    }
                    return [$publishedComment, $approvedBefore];
                });
                if (is_array($publishedComment)) {
                    $this->notifyPreviousCommenters($pageKey, $publishedComment, $approvedBefore);
                }
                break;

            case 'delete_pending':
            case 'delete_approved':
                $status = $action === 'delete_pending' ? 'pending' : 'approved';
                $this->withPageLock($pageKey, function () use ($pageKey, $commentId, $status) {
                    $list = array_filter(
                        $this->loadComments($pageKey, $status),
                        fn($c) => $c['id'] !== $commentId
                    );
                    $this->saveComments($pageKey, $list, $status);
                });
                break;

            case 'clear_pending':
                $this->withPageLock($pageKey, function () use ($pageKey) {
                    $this->saveComments($pageKey, [], 'pending');
                });
                break;

            case 'clear_all':
                $this->withPageLock($pageKey, function () use ($pageKey) {
                    $this->saveComments($pageKey, [], 'pending');
                    $this->saveComments($pageKey, [], 'approved');
                });
                break;

            case 'test_smtp':
                $result = $this->testSmtpConnection($this->collectSmtpSettingsFromRequest());
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode($result);
                exit;
        }

        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => true]);
            exit;
        }

        $returnUrl = HTML_PATH_ADMIN_ROOT . 'configure-plugin/pluginComments';
        header('Location: ' . $returnUrl . '#tab-moderation');
        exit;
    }

    // ──────────────────────────────────────────────
    //  HELPER — ADMIN CONNECTÉ
    // ──────────────────────────────────────────────

    private function isUserLogged(): bool
    {
        global $login;
        return isset($login) && is_object($login) && method_exists($login, 'isLogged') && $login->isLogged();
    }

    /**
     * Verifie que l'utilisateur connecte possede l'un des roles Bludit indiques
     * (admin, editor, author).
     */
    private function userHasRole(array $roles): bool
    {
        global $login;
        if (!$this->isUserLogged() || !method_exists($login, 'role')) {
            return false;
        }
        return in_array((string) $login->role(), $roles, true);
    }

    // Moderation, reglages, test SMTP : meme niveau que configure-plugin (admin).
    private function canManageComments(): bool
    {
        return $this->userHasRole(['admin']);
    }

    // Activation des commentaires par page depuis l'editeur.
    private function canTogglePageComments(): bool
    {
        return $this->userHasRole(['admin', 'editor']);
    }

    // ──────────────────────────────────────────────
    //  HELPER — PAGES BLUDIT
    // ──────────────────────────────────────────────

    /** Cle des sauvegardes automatiques Bludit : "autosave-" suivi de l'UUID (32 hex) de la page. */
    private function isAutosaveKey(string $key): bool
    {
        return preg_match('/^autosave-[0-9a-f]{32}$/', $key) === 1;
    }

    public function getBluditPages(): array
    {
        $result = [];
        global $pages;

        try {
            if (isset($pages) && is_object($pages) && isset($pages->db)) {
                foreach ($pages->db as $key => $data) {
                    $type = (string) ($data['type'] ?? '');
                    if ($type === 'static') {
                        continue; // Skip static pages if desired
                    }
                    // Sauvegardes automatiques de l'editeur : reperees par leur type,
                    // independant de la langue (le suffixe du titre est traduit).
                    if ($type === 'autosave' || $this->isAutosaveKey((string) $key)) {
                        continue;
                    }
                    $title = (string) ($data['title'] ?? $key);
                    // Repli sur le titre (anciennes donnees sans type autosave).
                    $titleLower = $this->safeToLower($title);
                    if (
                        $this->safePos($titleLower, '[sauvegarde automatique]') !== false
                        || $this->safePos($titleLower, '[autosave]') !== false
                    ) {
                        continue;
                    }
                    $result[$key] = [
                        'key'   => $key,
                        'title' => $title,
                        'date'  => (string) ($data['date'] ?? ''),
                    ];
                }
                return $result;
            }
        } catch (Throwable $e) {}

        // Fallback — scan répertoire
        $pagesPath = defined('PATH_PAGES') ? PATH_PAGES : PATH_CONTENT . 'pages' . DS;
        if (is_dir($pagesPath)) {
            foreach (scandir($pagesPath) as $dir) {
                if ($dir === '.' || $dir === '..') {
                    continue;
                }
                if (is_dir($pagesPath . $dir) && !$this->isAutosaveKey($dir)) {
                    $result[$dir] = ['key' => $dir, 'title' => $dir];
                }
            }
        }
        return $result;
    }

    public function getPagesWithComments(): array
    {
        $allEntries = [];
        $result   = [];
        $base     = $this->commentsBasePath();
        $settings = $this->loadPageSettings();
        $allPages = $this->getBluditPages();
        $default  = $this->defaultCommentsEnabled();

        if (is_dir($base)) {
            foreach (scandir($base) as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $fullPath = $base . $entry;
                if (!is_dir($fullPath)) {
                    continue;
                }
                $bluditPage = $this->findBluditPageByStorageKey($entry, $allPages);
                $allEntries[$entry] = [
                    'key'        => $entry,
                    'displayKey' => (string) ($bluditPage['key'] ?? $entry),
                    'title'      => (string) ($bluditPage['title'] ?? $entry),
                    'date'       => (string) ($bluditPage['date'] ?? ''),
                    'pending'  => $this->loadComments($entry, 'pending'),
                    'approved' => $this->loadComments($entry, 'approved'),
                    'enabled'  => isset($settings[$entry]['enabled']) ? (bool) $settings[$entry]['enabled'] : ($default && $bluditPage !== null),
                ];
            }
        }

        // Ajouter les pages avec settings mais sans commentaires encore
        foreach ($settings as $key => $cfg) {
            if (!isset($allEntries[$key])) {
                $bluditPage = $this->findBluditPageByStorageKey((string) $key, $allPages);
                $allEntries[$key] = [
                    'key'        => $key,
                    'displayKey' => (string) ($bluditPage['key'] ?? $key),
                    'title'      => (string) ($bluditPage['title'] ?? $key),
                    'date'       => (string) ($bluditPage['date'] ?? ''),
                    'pending'  => [],
                    'approved' => [],
                    'enabled'  => isset($cfg['enabled']) ? (bool) $cfg['enabled'] : ($default && $bluditPage !== null),
                ];
            }
        }

        // Onglet moderation: ne garder que les pages avec commentaires actives.
        foreach ($allEntries as $key => $entry) {
            if (!empty($entry['enabled'])) {
                $result[$key] = $entry;
            }
        }

        // Tri : commentaires en attente (desc), puis date de publication (plus recente
        // d'abord, comme l'onglet Pages), puis titre. Date Bludit "Y-m-d H:i:s" :
        // la comparaison de chaines suffit ; sans date (page supprimee) => en fin de liste.
        uasort($result, function (array $a, array $b): int {
            return (count($b['pending']) <=> count($a['pending']))
                ?: strcmp($b['date'], $a['date'])
                ?: strnatcasecmp($a['title'], $b['title']);
        });

        return $result;
    }

    // ──────────────────────────────────────────────
    //  HOOKS FRONTEND
    // ──────────────────────────────────────────────

    public function siteHead(): string
    {
        $url = HTML_PATH_PLUGINS . $this->directoryName() . '/css/front.css';
        return '<link rel="stylesheet" href="' . $url . '">' . "\n";
    }

    /**
     * @param bool $standalone true si rendu via siteBodyEnd (hors du conteneur du theme).
     */
    private function renderFrontComments(bool $standalone = false): string
    {
        global $page, $WHERE_AM_I;

        if ($this->frontCommentsRendered) {
            return '';
        }

        if ($WHERE_AM_I !== 'page' || !isset($page)) {
            return '';
        }

        $pageKey = $page->key();

        if (!$this->isCommentsEnabled($pageKey)) {
            return '';
        }

        $approvedComments = $this->loadComments($pageKey, 'approved');
        $csrfToken        = $this->csrfToken();
        $pageUrl          = $page->permalink();
        $successMsg       = $this->getFlash('success');
        $errorMsg         = $this->getFlash('error');
        $commentsPerPage  = max(1, $this->getIntSetting('commentsPerPage', 10));
        $commentOrder     = $this->getStringSetting('commentOrder', 'desc');
        if (!in_array($commentOrder, ['asc', 'desc'], true)) {
            $commentOrder = 'desc';
        }
        $maxLen           = max(1, $this->getIntSetting('maxCommentLength', 1000));
        // L'option "me notifier" n'est proposee que si l'envoi est reellement
        // possible (memes criteres que l'envoi des notifications).
        $smtpEnabled      = $this->canSendSmtpNotification($this->getSmtpSettingsFromConfig());
        $pluginUrl        = HTML_PATH_PLUGINS . $this->directoryName() . '/';
        $plugin           = $this;

        ob_start();
        include __DIR__ . '/views/front.php';
        $this->frontCommentsRendered = true;
        return ob_get_clean();
    }

    public function pageEnd(): string
    {
        return $this->renderFrontComments();
    }

    public function siteBodyEnd(): string
    {
        return $this->renderFrontComments(true);
    }

    // ──────────────────────────────────────────────
    //  HOOKS ADMIN
    // ──────────────────────────────────────────────

    public function adminHead(): string
    {
        global $layout;
        if (in_array((string) ($layout['slug'] ?? ''), ['new-content', 'edit-content'], true)) {
            // Avant le rendu de la vue : l'editeur affiche alors la case dans l'onglet "Personnalise".
            $this->ensureCommentsCustomField();
        }

        $cssUrl = HTML_PATH_PLUGINS . $this->directoryName() . '/css/admin.css';
        $jsUrl  = HTML_PATH_PLUGINS . $this->directoryName() . '/js/admin.js';
        return '<link rel="stylesheet" href="' . $cssUrl . '">' . "\n"
             . $this->adminI18nJson()
             . '<script src="' . $jsUrl . '" defer></script>' . "\n";
    }

    /**
     * Traductions utilisees par admin.js, en bloc JSON non execute (compatible CSP).
     * Emis uniquement sur la page du plugin.
     */
    private function adminI18nJson(): string
    {
        global $layout;

        $slug   = isset($layout['slug']) ? (string) $layout['slug'] : '';
        $params = isset($layout['parameters']) ? (string) $layout['parameters'] : '';
        if ($slug !== 'configure-plugin' || $params !== $this->className()) {
            return '';
        }

        $keys = [
            'enabled'            => 'status_enabled',
            'disabled'           => 'status_disabled',
            'errorAction'        => 'admin_error_action',
            'savingError'        => 'admin_saved_error',
            'savingNetworkError' => 'admin_saved_network_error',
            'smtpTestRunning'    => 'setting_smtp_test_running',
            'confirmDelete'      => 'admin_confirm_delete',
            'paginationModeration' => 'admin_pagination_moderation',
            'paginationPages'    => 'admin_pagination_pages',
            'bulkConfirmEnable'  => 'admin_bulk_confirm_enable',
            'bulkConfirmDisable' => 'admin_bulk_confirm_disable',
        ];
        $strings = [];
        foreach ($keys as $jsKey => $key) {
            $strings[$jsKey] = $this->t($key);
        }

        $json = json_encode($strings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return '';
        }
        return '<script type="application/json" id="blc-i18n">' . $json . '</script>' . "\n";
    }

    /**
     * Editeur de page : la case du custom field reflete page-settings.json
     * (source de verite, aussi modifiable depuis l'onglet Pages du plugin).
     * Nouvelle page : la case suit le reglage "active par defaut".
     * Modification en memoire uniquement, avant le rendu de la vue.
     */
    public function adminBodyBegin(): string
    {
        global $layout, $page;

        $slug = (string) ($layout['slug'] ?? '');
        if ($slug === 'new-content') {
            $this->checkCommentsFieldForNewPage();
            return '';
        }

        if ($slug !== 'edit-content' || !isset($page) || !is_object($page)
            || !method_exists($page, 'getValue') || !method_exists($page, 'setField')) {
            return '';
        }

        $custom = $page->getValue('custom');
        if (!is_array($custom)) {
            $custom = [];
        }
        $custom[self::CUSTOM_FIELD] = ['value' => $this->isCommentsEnabled((string) $page->key())];
        $page->setField('custom', $custom);

        return '';
    }

    /**
     * Bludit coche une case bool de nouvelle page si sa definition porte "checked" :
     * ajout en memoire seulement (jamais enregistre dans les reglages du site).
     */
    private function checkCommentsFieldForNewPage(): void
    {
        global $site;
        if (!$this->defaultCommentsEnabled() || !isset($site) || !is_object($site)
            || !method_exists($site, 'customFields') || !property_exists($site, 'db') || !is_array($site->db)) {
            return;
        }
        $fields = $site->customFields();
        if (!is_array($fields) || !isset($fields[self::CUSTOM_FIELD]) || !is_array($fields[self::CUSTOM_FIELD])) {
            return;
        }
        $fields[self::CUSTOM_FIELD]['checked'] = true;
        $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            $site->db['customFields'] = class_exists('Sanitize') ? Sanitize::html($json) : $json;
        }
    }

    public function afterPageCreate($key = null)
    {
        $this->syncCommentsFromEditor($key);
    }

    public function afterPageModify($key = null)
    {
        $this->syncCommentsFromEditor($key);
    }

    /**
     * Enregistre dans page-settings.json la valeur de la case envoyee par l'editeur.
     * Ignore les enregistrements sans le champ (brouillon automatique, API)
     * et les roles non autorises (meme regle que l'onglet Pages).
     */
    private function syncCommentsFromEditor($key): void
    {
        if (!is_string($key) || $key === '') {
            return;
        }
        $posted = $_POST['custom'] ?? null;
        if (!is_array($posted) || !array_key_exists(self::CUSTOM_FIELD, $posted)) {
            return;
        }
        if (!$this->canTogglePageComments()) {
            return;
        }
        $this->setPageCommentsEnabled($key, (string) $posted[self::CUSTOM_FIELD] === '1');
    }

    /**
     * Declare le custom field dans les reglages du site s'il est absent.
     * Fusion avec les champs existants ; un champ deja present (eventuellement
     * personnalise par l'administrateur) n'est jamais modifie.
     */
    private function ensureCommentsCustomField(): void
    {
        global $site;
        if (!isset($site) || !is_object($site) || !method_exists($site, 'customFields') || !method_exists($site, 'set')) {
            return;
        }
        $fields = $site->customFields();
        if (!is_array($fields)) {
            $fields = [];
        }
        if (isset($fields[self::CUSTOM_FIELD])) {
            return;
        }
        $fields[self::CUSTOM_FIELD] = [
            'type'  => 'bool',
            'label' => $this->t('editor_field_label'),
            'tip'   => $this->t('editor_field_tip'),
        ];
        $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            $site->set(['customFields' => $json]);
        }
    }

    private function removeCommentsCustomField(): void
    {
        global $site;
        if (!isset($site) || !is_object($site) || !method_exists($site, 'customFields') || !method_exists($site, 'set')) {
            return;
        }
        $fields = $site->customFields();
        if (!is_array($fields) || !isset($fields[self::CUSTOM_FIELD])) {
            return;
        }
        unset($fields[self::CUSTOM_FIELD]);
        $json = empty($fields) ? '{}' : json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            $site->set(['customFields' => $json]);
        }
    }

    public function uninstall()
    {
        $this->removeCommentsCustomField();
        return parent::uninstall();
    }

    public function adminSidebar(): string
    {
        // Le lien mene a configure-plugin, reserve au role admin.
        if (!$this->canManageComments()) {
            return '';
        }

        $url = HTML_PATH_ADMIN_ROOT . 'configure-plugin/pluginComments';
        $totalPending = 0;
        foreach ($this->getPagesWithComments() as $pageComments) {
            $totalPending += count($pageComments['pending']);
        }

        $badge = $totalPending > 0
            ? '<span class="blc-sidebar-badge" aria-label="' . htmlspecialchars($this->t('admin_sidebar_pending_aria', ['count' => (int) $totalPending]), ENT_QUOTES, 'UTF-8') . '">' . (int) $totalPending . '</span>'
            : '';

        return '<li class="nav-item">'
             . '<a class="nav-link blc-sidebar-link" href="' . $url . '">'
             . '<span class="blc-sidebar-link__label"><i class="fa fa-comments-o"></i>&nbsp;&nbsp;' . htmlspecialchars($this->t('sidebar_comments'), ENT_QUOTES, 'UTF-8') . ' ' . $badge .'</span>'
             . '</a></li>' . "\n";
    }

    // ──────────────────────────────────────────────
    //  FORMULAIRE DE CONFIGURATION (admin)
    // ──────────────────────────────────────────────

    public function form(): string
    {
        $pagesWithComments = $this->getPagesWithComments();
        $allBluditPages    = $this->getBluditPages();
        $pageSettings      = $this->loadPageSettings();

        // Compteurs globaux
        $totalPending  = 0;
        $totalApproved = 0;
        foreach ($pagesWithComments as $p) {
            $totalPending  += count($p['pending']);
            $totalApproved += count($p['approved']);
        }

        // Récupération des valeurs de config
        // Memes sources que le traitement front (runtime puis dbFields).
        $requireApproval  = $this->getBoolSetting('requireApproval', true);
        $defaultEnabled   = $this->defaultCommentsEnabled();
        $commentsPerPage  = max(1, $this->getIntSetting('commentsPerPage', 10));
        $minCommentLength = max(1, $this->getIntSetting('minCommentLength', 10));
        $maxCommentLength = max(1, $this->getIntSetting('maxCommentLength', 1000));
        $rateLimitSeconds = max(0, $this->getIntSetting('rateLimitSeconds', 300));
        $smtpEnabled      = (bool) $this->getValue('smtpEnabled');
        // Valeurs decodees : la vue les echappe une seule fois a l'affichage
        // (evite le double echappement &amp;amp; a chaque enregistrement).
        $smtpHost         = (string) $this->getValue('smtpHost', false);
        $smtpPort         = max(1, (int) $this->getValue('smtpPort'));
        $smtpEncryption   = (string) $this->getValue('smtpEncryption');
        if (!in_array($smtpEncryption, ['none', 'tls', 'ssl'], true)) {
            $smtpEncryption = 'tls';
        }
        $smtpAuth         = (bool) $this->getValue('smtpAuth');
        $smtpUsername     = (string) $this->getValue('smtpUsername', false);
        $smtpPassword     = (string) $this->getValue('smtpPassword', false);
        $smtpFromEmail    = (string) $this->getValue('smtpFromEmail', false);
        $smtpFromName     = (string) $this->getValue('smtpFromName', false);
        $adminNotifyEmail = (string) $this->getValue('adminNotifyEmail', false);
        $checkForUpdates  = (bool)   $this->getValue('checkForUpdates');
        $commentOrder     = $this->getStringSetting('commentOrder', 'desc');
        if (!in_array($commentOrder, ['asc', 'desc'], true)) {
            $commentOrder = 'desc';
        }
        $altchaAlgorithm  = $this->getStringSetting('altchaAlgorithm', 'SHA-256');
        if (!in_array($altchaAlgorithm, ['SHA-256', 'SHA-384', 'SHA-512'], true)) {
            $altchaAlgorithm = 'SHA-256';
        }

        $dateFormat        = $this->normalizeDateFormat($this->getStringSetting('dateFormat', ''));
        $dateFormatPreview = $this->formatCommentDate(date('Y-m-d H:i:s'));
        $adminPerPage        = $this->normalizeAdminPerPage($this->getIntSetting('adminPerPage', self::ADMIN_PER_PAGE_DEFAULT));
        $adminPerPageOptions = self::ADMIN_PER_PAGE_OPTIONS;

        $updateAvailable = false;
        $latestVersion   = '';
        if ($checkForUpdates) {
            $latestVersion   = $this->fetchRemoteVersion();
            $updateAvailable = $this->isNewerVersion($latestVersion, $this->getLocalVersion());
        }

        $csrfToken = $this->csrfToken();
        $plugin = $this;

        ob_start();
        include __DIR__ . '/views/admin.php';
        return ob_get_clean();
    }
}
