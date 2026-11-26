
<?php
/**
 * Joomla Image and PDF Cleanup Script
 * -----------------------------------
 * Moves or deletes unused images and PDF files from /images
 * that are not referenced in the database.
 *
 * Features:
 *  - Handles images and PDFs in HTML fields and JSON fields
 *  - Supports Joomla tables: content, categories, menu, modules, fields_values
 *  - Extracts Joomla image keys
 *  - Recognises PDF links in HTML, JSON and plain text
 *  - Whitelisted folders (banners, headers, sampledata) are never touched
 *  - Dry-run mode (--dry-run) shows actions without changing files
 *  - Delete mode (--delete) deletes unused files instead of moving
 *  - Quiet mode (--quiet) suppresses console output for cron jobs
 *  - Logs all actions to cleanup-log.txt
 *  - Maintains subfolder structure in /unused
 */

// Enable error reporting
error_reporting(E_ALL);
ini_set('display_errors', 1);

/***************************************
 * CONFIG DEFAULTS (CLI options override)
 ***************************************/
$dryRun = false;
$deleteInsteadOfMove = false;
$quiet = false;

// Paths
$rootPath   = __DIR__;
$imagesPath = $rootPath . '/images';
$unusedPath = $rootPath . '/unused';
$logFile    = $rootPath . '/cleanup-log.txt';

// Folders inside /images to never touch
$whitelistFolders = ['banners', 'headers', 'sampledata'];

// Supported file extensions
$supportedExtensions = [
    'jpg', 'jpeg', 'png', 'gif', 'webp',
    'avif', 'svg', 'bmp', 'tif', 'tiff',
    'pdf'
];

// Joomla configuration file
$dbConfig = $rootPath . '/configuration.php';
require_once $dbConfig;
$config = new JConfig();

/***************************************
 * CLI ARGUMENT PARSER
 ***************************************/
if (php_sapi_name() === 'cli') {
    global $argv;

    foreach ($argv as $arg) {
        switch ($arg) {
            case '--dry-run':
                $dryRun = true;
                break;

            case '--delete':
                $deleteInsteadOfMove = true;
                break;

            case '--quiet':
                $quiet = true;
                break;
        }
    }
}

/***************************************
 * LOGGING FUNCTION
 ***************************************/
function logMessage($msg)
{
    global $quiet, $logFile;

    if (!$quiet) {
        echo $msg . "\n";
    }

    file_put_contents(
        $logFile,
        "[" . date("Y-m-d H:i:s") . "] $msg\n",
        FILE_APPEND
    );
}

logMessage("=== Joomla Image and PDF Cleanup Started ===");

// Ensure /unused folder exists
if (!is_dir($unusedPath)) {
    mkdir($unusedPath, 0755, true);
}

/***************************************
 * DATABASE CONNECTION
 ***************************************/
$mysqli = new mysqli(
    $config->host,
    $config->user,
    $config->password,
    $config->db
);

if ($mysqli->connect_errno) {
    logMessage("DB connection failed: " . $mysqli->connect_error);
    die();
}

$mysqli->set_charset("utf8mb4");

/***************************************
 * TABLES CONFIGURATION
 ***************************************/
$tablesToScan = [
    [
        'table' => '#__content',
        'columns' => ['introtext', 'fulltext', 'images'],
        'jsonColumns' => ['images']
    ],
    [
        'table' => '#__categories',
        'columns' => ['description', 'params'],
        'jsonColumns' => ['params']
    ],
    [
        'table' => '#__contact_details',
        'columns' => ['image']
    ],
    [
        'table' => '#__menu',
        'columns' => ['params'],
        'jsonColumns' => ['params']
    ],
    [
        'table' => '#__modules',
        'columns' => ['content', 'params'],
        'jsonColumns' => ['params']
    ],
    [
        'table' => '#__fields_values',
        'columns' => ['value'],
        'jsonColumns' => ['value']
    ],
];

// Replace Joomla table prefix
foreach ($tablesToScan as &$entry) {
    $entry['table'] = str_replace(
        '#__',
        $config->dbprefix,
        $entry['table']
    );
}
unset($entry);

/***************************************
 * FILE EXTRACTION FUNCTION
 * Supports HTML, plain text and JSON
 ***************************************/
function extractFiles($text, $isJson = false)
{
    global $supportedExtensions;

    $results = [];

    if (!is_string($text) || trim($text) === '') {
        return $results;
    }

    // Normalise a file path
    $normalize = function ($path) use ($supportedExtensions) {

        $path = html_entity_decode(
            $path,
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );

        $path = trim($path, " \t\n\r\0\x0B\"'");

        // Remove Joomla suffixes
        $path = explode('#', $path)[0];

        // Remove query strings
        $path = explode('?', $path)[0];

        // Decode URL-encoded filenames
        $path = urldecode($path);

        // Ignore external URLs and data URLs
        if (
            preg_match('#^[a-z][a-z0-9+.-]*://#i', $path)
            || stripos($path, 'data:') === 0
        ) {
            return null;
        }

        // Normalise leading slash
        $path = ltrim($path, '/');

        // Only manage files inside /images
        if (strpos($path, 'images/') !== 0) {
            return null;
        }

        // Check supported file extensions
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (!in_array($extension, $supportedExtensions, true)) {
            return null;
        }

        return $path;
    };

    /***************************************
     * JSON EXTRACTION
     ***************************************/
    if ($isJson) {

        $data = json_decode($text, true);

        if (is_array($data)) {

            // Recursively inspect JSON values.
            // This also supports custom field structures.
            $walk = function ($value) use (&$walk, &$results, $normalize) {

                if (is_string($value)) {

                    $path = $normalize($value);

                    if ($path !== null) {
                        $results[] = $path;
                    }

                } elseif (is_array($value)) {

                    foreach ($value as $item) {
                        $walk($item);
                    }
                }
            };

            $walk($data);
        }
    }

    /***************************************
     * HTML ATTRIBUTE EXTRACTION
     * Handles href and src attributes
     ***************************************/
    preg_match_all(
        "~(?:href|src)\\s*=\\s*([\"'])(.*?)\\1~is",
        $text,
        $attributes,
        PREG_SET_ORDER
    );

    foreach ($attributes as $attribute) {

        $path = $normalize($attribute[2]);

        if ($path !== null) {
            $results[] = $path;
        }
    }

    /***************************************
     * RAW PATH EXTRACTION
     * Handles paths in HTML, JSON and text
     ***************************************/
    $pattern = "~(?<![a-z0-9+.-])/?images/[^\\s<>\"']+?\\.(?:"
        . implode('|', array_map('preg_quote', $supportedExtensions))
        . ")(?:[?#][^\\s<>\"']*)?~i";

    preg_match_all($pattern, $text, $matches);

    foreach ($matches[0] as $match) {

        $path = $normalize($match);

        if ($path !== null) {
            $results[] = $path;
        }
    }

    return array_values(array_unique($results));
}

/***************************************
 * STEP 1 – COLLECT REFERENCED DATABASE FILES
 ***************************************/
$dbFiles = [];

logMessage("Scanning database...");

foreach ($tablesToScan as $entry) {

    $jsonCols = $entry['jsonColumns'] ?? [];

    foreach ($entry['columns'] as $column) {

        $sql = "SELECT `$column` FROM `{$entry['table']}`";

        $res = $mysqli->query($sql);

        if (!$res) {
            logMessage("Failed query: $sql");
            continue;
        }

        while ($row = $res->fetch_assoc()) {

            $isJson = in_array($column, $jsonCols, true);

            $dbFiles = array_merge(
                $dbFiles,
                extractFiles($row[$column], $isJson)
            );
        }

        $res->free();
    }
}

$dbFiles = array_unique($dbFiles);

logMessage("Referenced files found: " . count($dbFiles));

/***************************************
 * STEP 2 – SCAN DISK FOR IMAGES AND PDFS
 ***************************************/
logMessage("Scanning /images directory...");

$diskFiles = [];

if (!is_dir($imagesPath)) {
    logMessage("Images directory not found: $imagesPath");
    die();
}

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(
        $imagesPath,
        RecursiveDirectoryIterator::SKIP_DOTS
    )
);

foreach ($iterator as $file) {

    if (!$file->isFile()) {
        continue;
    }

    $relative = str_replace(
        $rootPath . '/',
        '',
        $file->getPathname()
    );

    $relative = str_replace('\\', '/', $relative);

    // Skip whitelisted folders
    foreach ($whitelistFolders as $folder) {

        if (
            strpos($relative, "images/$folder/") === 0
            || $relative === "images/$folder"
        ) {
            continue 2;
        }
    }

    // Skip /unused folder
    if (strpos($relative, "images/unused/") === 0) {
        continue;
    }

    // Only scan supported file extensions
    $extension = strtolower($file->getExtension());

    if (!in_array($extension, $supportedExtensions, true)) {
        continue;
    }

    $diskFiles[] = $relative;
}

sort($diskFiles);

logMessage("Files found on disk: " . count($diskFiles));

/***************************************
 * STEP 3 – DETERMINE UNUSED FILES
 ***************************************/
$unused = array_diff($diskFiles, $dbFiles);
$unused = array_unique($unused);

logMessage("Unused images and PDFs detected: " . count($unused));

/***************************************
 * STEP 4 – MOVE OR DELETE UNUSED FILES
 ***************************************/
foreach ($unused as $file) {

    $source = "$rootPath/$file";

    // Maintain folder structure in /unused
    $relativeSub = substr($file, strlen('images/'));

    $target = "$unusedPath/$relativeSub";
    $targetDir = dirname($target);

    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    if (!file_exists($source)) {
        logMessage("Missing (skipped): $file");
        continue;
    }

    if ($dryRun) {

        logMessage(
            "[DRY RUN] Would "
            . ($deleteInsteadOfMove ? "delete" : "move")
            . ": $file"
        );

        continue;
    }

    if ($deleteInsteadOfMove) {

        if (unlink($source)) {
            logMessage("Deleted: $file");
        } else {
            logMessage("FAILED to delete: $file");
        }

    } else {

        if (rename($source, $target)) {
            logMessage("Moved: $file -> unused/$relativeSub");
        } else {
            logMessage("FAILED to move: $file");
        }
    }
}

logMessage("=== Joomla Image and PDF Cleanup Complete ===");

if (!$quiet) {
    echo "Done.\n";
}
