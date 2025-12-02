<?php
/**
 * PLAN
 * -----------------------------------------------------------------------------
 * 1. DATABASE SCHEMA
 *    We assume a database exists. The table `latex_templates` stores the templates.
 *    See "HOW TO TEST" at the bottom for the CREATE TABLE SQL.
 * 
 * 2. FOLDERS
 *    - storage/latex_temp: For temporary compilation (preview).
 *    - storage/latex_pdfs: For saved permanent PDFs.
 *    These must be writable by the web server.
 * 
 * 3. PLACEHOLDER REPLACEMENT
 *    - Scalars: {{variable_name}} replaced from $scalarContext.
 *    - Loops: {{#foreach list_name}} ... {{/foreach}} replaced from $listContext.
 *    - We process loops first (expanding them), then scalars.
 *    - All inserted values are escaped for LaTeX special characters.
 * 
 * 4. BUTTONS
 *    - Compile LaTeX: AJAX POST -> Generates PDF in temp folder -> Returns URL -> Updates Iframe.
 *    - Save Compile: AJAX POST -> Updates/Inserts row in `latex_templates`.
 *    - Save PDF: AJAX POST -> Generates PDF in permanent folder -> Updates `last_pdf_path` in DB.
 * 
 * 5. SEEDER
 *    - Runs on page load (GET).
 *    - Checks if `latex_templates` count is 0.
 *    - If 0, inserts the Default Sample Template.
 * -----------------------------------------------------------------------------
 */

// =============================================================================
// CONFIGURATION
// =============================================================================

// Database Connection
define('DB_HOST', 'localhost');
define('DB_NAME', 'latex_db'); // CHANGE THIS to your actual database name
define('DB_USER', 'root');
define('DB_PASS', '');

// LaTeX Configuration
// Ensure 'typst' is in your PATH
define('TYPST_BINARY', __DIR__ . '/typst.exe'); 

// Directories (Absolute paths recommended)
define('BASE_DIR', __DIR__);
define('STORAGE_TEMP', BASE_DIR . '/storage/latex_temp');
define('STORAGE_PDFS', BASE_DIR . '/storage/latex_pdfs');

// =============================================================================
// DATA CONTEXT (MOCK DATA)
// =============================================================================

$seriesMetadata = [
    'series_voltage'       => '5V',
    'series_notes'         => 'Example notes for this series.',
    'series_product_image' => 'test.png' // Use relative path with forward slashes for LaTeX compatibility
];

$seriesCustomFields = [
    'acf.impedance' => '10 mΩ',
    'acf.dcr'       => '20 mΩ',
    'acf.irms'      => '5 A'
];

$specRows = [
    ['label' => 'Part A', 'value' => '10uH'],
    ['label' => 'Part B', 'value' => '22uH'],
    ['label' => 'Part C', 'value' => '47uH'],
];

$notesList = [
    ['text' => 'Note 1 about the series'],
    ['text' => 'Note 2 about rating'],
    ['text' => 'Note 3: Keep dry'],
];

// Define available properties for each list variable (for user documentation)
$listVariableProperties = [
    'spec_rows' => ['label', 'value'],
    'notes_list' => ['text']
];

// Merge for easier access
$scalarContext = array_merge($seriesMetadata, $seriesCustomFields);
$listContext = [
    'spec_rows'  => $specRows,
    'notes_list' => $notesList,
];

// =============================================================================
// HELPER FUNCTIONS
// =============================================================================

/**
 * Escapes special LaTeX characters.
 */
function latex_escape($value) {
    if ($value === null) return '';
    // Characters to escape: \ % _ & # $ { } ~ ^
    // Note: Backslash is tricky, usually replaced with \textbackslash{}
    $map = [
        '\\' => '\\\\',
        '#'  => '\\#',
        '$'  => '\\$',
        '*'  => '\\*',
        '_'  => '\\_',
        '['  => '\\[',
        ']'  => '\\]',
        '<'  => '\\<',
        '>'  => '\\>',
        '@'  => '\\@',
        '='  => '\\=',
        '~'  => '\\~',
        '`'  => '\\`',
        // Common symbols - Typst handles UTF-8 natively, but we can map if needed
        // 'Ω'  => '$\\Omega$', // Not needed for Typst if file is UTF-8
        // 'μ'  => '$\\mu$',
        // '°'  => '$^\\circ$',
    ];
    return str_replace(array_keys($map), array_values($map), (string)$value);
}

/**
 * Expands {{#foreach list}} ... {{/foreach}} blocks.
 */
function render_foreach_loops($template, $listContext) {
    // Regex to find foreach blocks. 
    // s modifier (PCRE_DOTALL) allows . to match newlines
    $pattern = '/\{\{#foreach\s+(\w+)\}\}(.*?)\{\{\/foreach\}\}/s';
    
    return preg_replace_callback($pattern, function($matches) use ($listContext) {
        $listName = $matches[1];
        $innerContent = $matches[2];
        
        if (!isset($listContext[$listName]) || !is_array($listContext[$listName])) {
            return ''; // List not found or empty
        }
        
        $buffer = '';
        foreach ($listContext[$listName] as $item) {
            // Replace {{item.key}} within the inner content
            $itemContent = $innerContent;
            // Find all {{item.key}} tokens
            $itemContent = preg_replace_callback('/\{\{item\.(\w+)\}\}/', function($m) use ($item) {
                $key = $m[1];
                return isset($item[$key]) ? latex_escape($item[$key]) : '';
            }, $itemContent);
            $buffer .= $itemContent;
        }
        return $buffer;
    }, $template);
}

/**
 * Replaces {{variable}} placeholders.
 * Special handling for image paths - they are NOT escaped to preserve file paths.
 */
function render_scalars($template, $scalarContext) {
    return preg_replace_callback('/\{\{([\w\.]+)\}\}/', function($matches) use ($scalarContext) {
        $key = $matches[1];
        if (!isset($scalarContext[$key])) {
            return $matches[0];
        }
        
        $value = $scalarContext[$key];
        
        // Don't escape image paths - they need to remain as-is for LaTeX
        // Image variables typically contain 'image', 'photo', 'picture', 'graphic' in their name
        if (stripos($key, 'image') !== false || 
            stripos($key, 'photo') !== false || 
            stripos($key, 'picture') !== false || 
            stripos($key, 'graphic') !== false) {
            // Convert Windows backslashes to forward slashes for LaTeX compatibility
            return str_replace('\\', '/', $value);
        }
        
        return latex_escape($value);
    }, $template);
}

/**
 * Compiles LaTeX content to PDF.
 * Returns ['success' => bool, 'pdf_path' => string|null, 'error' => string|null]
 */
function compile_latex_to_pdf($texContent, $outputDir, $outputBaseName) {
    // Ensure output directory exists
    if (!is_dir($outputDir)) {
        if (!mkdir($outputDir, 0777, true)) {
            return ['success' => false, 'error' => "Failed to create directory: $outputDir"];
        }
    }

    $typFile = $outputDir . DIRECTORY_SEPARATOR . $outputBaseName . '.typ';
    if (file_put_contents($typFile, $texContent) === false) {
        return ['success' => false, 'error' => "Failed to write .typ file: $typFile"];
    }

    // Extract image paths from Typst content
    // Matches #image("filename.png", ...)
    preg_match_all('/#image\s*\(\s*"([^"]+)"/', $texContent, $matches);
    $images = array_unique($matches[1] ?? []);

    foreach ($images as $imgName) {
        $sourcePath = BASE_DIR . '/' . $imgName;
        $destPath = $outputDir . '/' . $imgName;
        
        // Skip if source doesn't exist or is outside basedir (basic security check)
        if (file_exists($sourcePath) && strpos(realpath($sourcePath), BASE_DIR) === 0) {
            copy($sourcePath, $destPath);
        } else {
            // Create a fallback 1x1 pixel PNG if source is missing or invalid
            // Only if destination doesn't exist (to avoid overwriting if somehow already there)
            if (!file_exists($destPath)) {
                $base64Png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
                file_put_contents($destPath, base64_decode($base64Png));
            }
        }
    }

    // Build command
    // typst compile <input> <output>
    // We set the root to the output directory so it can find the image
    $pdfFile = $outputDir . DIRECTORY_SEPARATOR . $outputBaseName . '.pdf';
    
    $cmd = sprintf(
        '%s compile --root %s %s %s',
        escapeshellcmd(TYPST_BINARY),
        escapeshellarg($outputDir),
        escapeshellarg($typFile),
        escapeshellarg($pdfFile)
    );

    // Capture stderr as well
    $output = [];
    $returnVar = 0;
    exec($cmd . ' 2>&1', $output, $returnVar);

    if ($returnVar === 0 && file_exists($pdfFile)) {
        // Clean up source file to save space (optional)
        // if (file_exists($typFile)) @unlink($typFile);
        
        return ['success' => true, 'pdf_path' => $pdfFile];
    } else {
        // Collect last few lines of log/output for debugging
        $logSnippet = implode("\n", array_slice($output, -10));
        return ['success' => false, 'error' => "typst failed (code $returnVar). Log:\n$logSnippet"];
    }
}

/**
 * Seeds the database with a default template if empty.
 */
function seed_default_template($pdo) {
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM latex_templates");
        $count = $stmt->fetchColumn();

        if ($count == 0) {
            $defaultLatex = <<<'EOT'
#set page(paper: "a4", margin: 1in)
#set text(font: "Arial", lang: "en")

#align(center, text(17pt)[*Sample Product Datasheet*])
#align(center)[Generated System]
#align(center)[#datetime.today().display()]

= Specifications

#table(
  columns: (1fr, 1fr),
  [*Part Number*], [*Value*],
  {{#foreach spec_rows}}
  [{{item.label}}], [{{item.value}}],
  {{/foreach}}
)

= Additional Notes

{{#foreach notes_list}}
- {{item.text}}
{{/foreach}}

= Custom Fields
Impedance: {{acf.impedance}} \
DCR: {{acf.dcr}} \
Irms: {{acf.irms}}

= Product Image
#align(center)[
    #image("{{series_product_image}}", width: 5cm)
]
EOT;
            
            $sql = "INSERT INTO latex_templates (title, description, latex_code, created_at, updated_at) VALUES (:title, :desc, :code, NOW(), NOW())";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':title' => 'Sample LaTeX Template',
                ':desc'  => 'Initial seeded template using scalar variables and foreach loops.',
                ':code'  => $defaultLatex
            ]);
        }
    } catch (Exception $e) {
        // If table doesn't exist or DB error, we might fail silently or log it.
        // For this single-file script, we'll just continue, but the page might show errors later.
    }
}

/**
 * Cleans up old temporary preview files (older than 1 hour).
 */
function cleanup_old_temp_files() {
    $tempDir = STORAGE_TEMP;
    if (!is_dir($tempDir)) return;
    
    $files = glob($tempDir . '/preview_*');
    $oneHourAgo = time() - 3600;
    
    foreach ($files as $file) {
        if (is_file($file) && filemtime($file) < $oneHourAgo) {
            @unlink($file);
        }
    }
}

/**
 * Creates the necessary tables if they don't exist.
 */
function ensure_tables_exist($pdo) {
    $sql = "CREATE TABLE IF NOT EXISTS latex_templates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        description TEXT NULL,
        latex_code LONGTEXT NOT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        last_pdf_path VARCHAR(500) NULL,
        last_pdf_generated_at DATETIME NULL
    )";
    $pdo->exec($sql);
}

// =============================================================================
// MAIN BACKEND LOGIC
// =============================================================================

// Connect to DB
try {
    $dsn = "mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4";
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    // If it's an AJAX request, return JSON error
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Database connection failed: ' . $e->getMessage()]);
        exit;
    }
    die("Database connection failed. Please check configuration at top of file. Error: " . $e->getMessage());
}

// Handle AJAX POST Requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $action = $_POST['action'];

    try {
        if ($action === 'compile') {
            $latexCode = $_POST['latex_code'] ?? '';
            
            // 1. Render
            $processed = render_foreach_loops($latexCode, $listContext);
            $processed = render_scalars($processed, $scalarContext);
            
            // 2. Compile - Use fixed name for preview to avoid duplicate files
            $baseName = 'preview_latest';
            $result = compile_latex_to_pdf($processed, STORAGE_TEMP, $baseName);
            
            if ($result['success']) {
                // Return URL relative to this script. Assuming storage is in same dir.
                // We need a way to serve this file. Direct access assumes web server allows it.
                $webPath = 'storage/latex_temp/' . $baseName . '.pdf';
                echo json_encode(['success' => true, 'pdf_url' => $webPath]);
            } else {
                echo json_encode(['success' => false, 'error' => $result['error']]);
            }

        } elseif ($action === 'save_template') {
            $id = !empty($_POST['template_id']) ? $_POST['template_id'] : null;
            $title = $_POST['title'] ?? 'Untitled';
            $desc = $_POST['description'] ?? '';
            $code = $_POST['latex_code'] ?? '';

            if ($id) {
                $stmt = $pdo->prepare("UPDATE latex_templates SET title = ?, description = ?, latex_code = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$title, $desc, $code, $id]);
                $newId = $id;
            } else {
                $stmt = $pdo->prepare("INSERT INTO latex_templates (title, description, latex_code, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())");
                $stmt->execute([$title, $desc, $code]);
                $newId = $pdo->lastInsertId();
            }
            
            // Fetch updated date
            $stmt = $pdo->prepare("SELECT updated_at FROM latex_templates WHERE id = ?");
            $stmt->execute([$newId]);
            $updatedAt = $stmt->fetchColumn();

            echo json_encode(['success' => true, 'template_id' => $newId, 'updated_at' => $updatedAt]);

        } elseif ($action === 'save_pdf') {
            $id = !empty($_POST['template_id']) ? $_POST['template_id'] : null;
            $code = $_POST['latex_code'] ?? '';
            
            if (!$id) {
                throw new Exception("Please save the template first before saving PDF.");
            }

            // 1. Render
            $processed = render_foreach_loops($code, $listContext);
            $processed = render_scalars($processed, $scalarContext);

            // 2. Compile to permanent storage
            $baseName = 'template_' . $id . '_' . date('YmdHis');
            $result = compile_latex_to_pdf($processed, STORAGE_PDFS, $baseName);

            if ($result['success']) {
                $webPath = 'storage/latex_pdfs/' . $baseName . '.pdf';
                
                // Update DB
                $stmt = $pdo->prepare("UPDATE latex_templates SET last_pdf_path = ?, last_pdf_generated_at = NOW() WHERE id = ?");
                $stmt->execute([$webPath, $id]);

                echo json_encode(['success' => true, 'pdf_url' => $webPath]);
            } else {
                echo json_encode(['success' => false, 'error' => $result['error']]);
            }

        } elseif ($action === 'delete_template') {
            $id = $_POST['template_id'] ?? null;
            if ($id) {
                $stmt = $pdo->prepare("DELETE FROM latex_templates WHERE id = ?");
                $stmt->execute([$id]);
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'error' => 'No ID provided']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
        }
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// GET Request Handling

// 1. Ensure Tables Exist & Run Seeder
ensure_tables_exist($pdo);
seed_default_template($pdo);
cleanup_old_temp_files();

// 2. Fetch all templates for the list
$stmt = $pdo->query("SELECT id, title, updated_at, last_pdf_path FROM latex_templates ORDER BY updated_at DESC");
$templates = $stmt->fetchAll();

// 3. Check if specific ID requested to load
$loadedTemplate = null;
if (isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM latex_templates WHERE id = ?");
    $stmt->execute([$_GET['id']]);
    $loadedTemplate = $stmt->fetch();
}

// Default content if new
$defaultLatexCode = $loadedTemplate ? $loadedTemplate['latex_code'] : (
    // If no template loaded, use the same default as the seeder for convenience
    // or just empty. Let's use the seeder's default logic if it was just seeded, 
    // but here we hardcode the sample for "New Template" state.
<<<'EOT'
#set page(paper: "a4", margin: 1in)
#set text(font: "Arial", lang: "en")

#align(center, text(17pt)[*Sample Product Datasheet*])
#align(center)[Generated System]
#align(center)[#datetime.today().display()]

= Series Information
*Voltage:* {{series_voltage}} \
*Notes:* {{series_notes}}

= Specifications

#table(
  columns: (1fr, 1fr),
  [*Part Number*], [*Value*],
  {{#foreach spec_rows}}
  [{{item.label}}], [{{item.value}}],
  {{/foreach}}
)

= Additional Notes

{{#foreach notes_list}}
- {{item.text}}
{{/foreach}}

= Product Image
#align(center)[
    #image("{{series_product_image}}", width: 5cm)
]
EOT
);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Typst Templating System</title>
    <!-- Bootstrap 5 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- DataTables -->
    <link href="https://cdn.datatables.net/1.13.4/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <style>
        body { background-color: #f8f9fa; padding-bottom: 50px; }
        .chip-group { margin-bottom: 15px; }
        .chip { 
            cursor: pointer; 
            margin-right: 5px; 
            margin-bottom: 5px; 
            display: inline-block;
        }
        .editor-container { height: 600px; display: flex; flex-direction: column; }
        #latex_code { flex-grow: 1; font-family: monospace; font-size: 14px; }
        .preview-container { height: 600px; border: 1px solid #dee2e6; background: #fff; }
        iframe { width: 100%; height: 100%; border: none; }
    </style>
</head>
<body>

<div class="container-fluid mt-4">
    <div class="row mb-3">
        <div class="col-12">
            <h2>Typst Templating System</h2>
        </div>
    </div>

    <!-- Variable Palette -->
    <div class="card mb-4">
        <div class="card-header bg-light"><strong>Variables Palette</strong> (Click to insert)</div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-4">
                    <h6>Series Metadata</h6>
                    <div class="chip-group">
                        <?php foreach(array_keys($seriesMetadata) as $key): ?>
                            <span class="badge bg-primary chip" onclick="insertText('{{<?php echo $key; ?>}}')"><?php echo $key; ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="col-md-4">
                    <h6>Series Custom Fields</h6>
                    <div class="chip-group">
                        <?php foreach(array_keys($seriesCustomFields) as $key): ?>
                            <span class="badge bg-info text-dark chip" onclick="insertText('{{<?php echo $key; ?>}}')"><?php echo $key; ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="col-md-4">
                    <h6>List Variables (Loops)</h6>
                    <?php foreach(array_keys($listContext) as $key): ?>
                        <div class="mb-3">
                            <span class="badge bg-success chip" 
                                  onclick="insertLoop('<?php echo $key; ?>', <?php echo json_encode($listVariableProperties[$key] ?? []); ?>)">
                                <?php echo $key; ?>
                            </span>
                            <div class="ms-3 mt-1">
                                <small class="text-muted">
                                    <strong>Available items:</strong>
                                    <?php 
                                        $props = $listVariableProperties[$key] ?? [];
                                        if (!empty($props)) {
                                            foreach ($props as $prop) {
                                                echo "<code>item.{$prop}</code> ";
                                            }
                                        } else {
                                            echo "<em>No properties defined</em>";
                                        }
                                    ?>
                                </small>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Main Editor & Preview -->
    <form id="templateForm">
        <input type="hidden" id="template_id" name="template_id" value="<?php echo $loadedTemplate['id'] ?? ''; ?>">
        
        <div class="row mb-3">
            <div class="col-md-8">
                <label class="form-label">Template Title</label>
                <input type="text" class="form-control" id="title" name="title" value="<?php echo htmlspecialchars($loadedTemplate['title'] ?? ''); ?>" placeholder="Enter template title">
            </div>
            <div class="col-md-4">
                <label class="form-label">Description</label>
                <input type="text" class="form-control" id="description" name="description" value="<?php echo htmlspecialchars($loadedTemplate['description'] ?? ''); ?>" placeholder="Optional description">
            </div>
        </div>

        <div class="row">
            <!-- Code Editor -->
            <div class="col-md-6">
                <div class="card editor-container">
                    <div class="card-header">
                        Code Editor
                    </div>
                    <textarea class="form-control p-3" id="latex_code" name="latex_code" spellcheck="false"><?php echo htmlspecialchars($defaultLatexCode); ?></textarea>
                </div>
                
                <!-- Action Buttons -->
                <div class="mt-3 d-flex gap-2">
                    <button type="button" class="btn btn-primary" id="btnCompile">
                        <i class="bi bi-play-fill"></i> Compile LaTeX
                    </button>
                    <button type="button" class="btn btn-secondary" id="btnSaveTemplate">
                        <i class="bi bi-save"></i> Save Template
                    </button>
                    <button type="button" class="btn btn-success" id="btnSavePdf">
                        <i class="bi bi-file-pdf"></i> Save PDF
                    </button>
                    <button type="button" class="btn btn-warning" id="btnReset">
                        <i class="bi bi-arrow-counterclockwise"></i> Reset Default
                    </button>
                    <a href="typst_templating.php" class="btn btn-outline-secondary ms-auto">New Template</a>
                </div>
                <div id="statusMessage" class="mt-2 text-info"></div>
                <div id="errorLog" class="mt-2 text-danger d-none" style="max-height: 200px; overflow-y: auto; font-size: 0.85em; white-space: pre-wrap; border: 1px solid #f5c6cb; padding: 10px; background-color: #f8d7da;"></div>
            </div>

            <!-- Preview -->
            <div class="col-md-6">
                <div class="card preview-container">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>Compile Result</span>
                        <span id="previewStatus" class="badge bg-secondary">Not compiled</span>
                    </div>
                    <div class="card-body p-0 bg-light d-flex align-items-center justify-content-center" id="iframeContainer">
                        <p class="text-muted">No compiled PDF yet. Click 'Compile LaTeX'.</p>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <hr class="my-5">

    <!-- Templates List -->
    <div class="row">
        <div class="col-12">
            <h4>Saved Templates</h4>
            <table id="templatesTable" class="table table-striped table-bordered" style="width:100%">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Title</th>
                        <th>Updated At</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($templates as $tpl): ?>
                    <tr id="row-<?php echo $tpl['id']; ?>">
                        <td><?php echo $tpl['id']; ?></td>
                        <td><?php echo htmlspecialchars($tpl['title']); ?></td>
                        <td><?php echo $tpl['updated_at']; ?></td>
                        <td>
                            <a href="?id=<?php echo $tpl['id']; ?>" class="btn btn-sm btn-primary">Load</a>
                            <button class="btn btn-sm btn-danger" onclick="deleteTemplate(<?php echo $tpl['id']; ?>)">Delete</button>
                            <?php if ($tpl['last_pdf_path']): ?>
                                <a href="<?php echo $tpl['last_pdf_path']; ?>" target="_blank" class="btn btn-sm btn-outline-dark">Download PDF</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Scripts -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>

<script>
$(document).ready(function() {
    $('#templatesTable').DataTable({
        order: [[2, 'desc']] // Sort by Updated At desc
    });

    // Auto-compile on page load
    $('#btnCompile').click();
});

// Insert text at cursor
function insertText(text) {
    const textarea = document.getElementById('latex_code');
    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    const val = textarea.value;
    textarea.value = val.substring(0, start) + text + val.substring(end);
    textarea.selectionStart = textarea.selectionEnd = start + text.length;
    textarea.focus();
}

// Insert loop scaffold with available properties shown in comments
function insertLoop(listName, properties = []) {
    // Build example based on available properties
    let itemExamples = '';
    if (properties.length > 0) {
        itemExamples = properties.map(prop => `[{{item.${prop}}]`).join(', ') + ',';
    } else {
        itemExamples = '[{{item.label}}], [{{item.value}}],';
    }
    
    // Build comment showing available properties
    const propertiesComment = properties.length > 0 
        ? `% Available properties: ${properties.join(', ')}\n`
        : '';
    
    const snippet = `\n${propertiesComment}{{#foreach ${listName}}}\n${itemExamples}\n{{/foreach}}\n`;
    insertText(snippet);
}

// AJAX Helper
function sendAjax(action, data, onSuccess) {
    $('#statusMessage').text('Processing ' + action + '...');
    $('#errorLog').addClass('d-none').text('');
    data.action = action;
    
    $.post('typst_templating.php', data, function(response) {
        if (response.success) {
            $('#statusMessage').text('Success!');
            onSuccess(response);
        } else {
            $('#statusMessage').text('Error occurred.');
            $('#errorLog').removeClass('d-none').text(response.error);
        }
    }, 'json').fail(function() {
        $('#statusMessage').text('Request failed.');
        $('#errorLog').removeClass('d-none').text('Server request failed (500). Check console for details.');
    });
}

// Reset Default
$('#btnReset').click(function() {
    if(!confirm('Replace current editor content with the default sample?')) return;
    const defaultCode = `#set page(paper: "a4", margin: 1in)
#set text(font: "Arial", lang: "en")

#align(center, text(17pt)[*Sample Product Datasheet*])
#align(center)[Generated System]
#align(center)[#datetime.today().display()]

= Specifications

#table(
  columns: (1fr, 1fr),
  [*Part Number*], [*Value*],
  {{#foreach spec_rows}}
  [{{item.label}}], [{{item.value}}],
  {{/foreach}}
)

= Additional Notes

{{#foreach notes_list}}
- {{item.text}}
{{/foreach}}

= Product Image
#align(center)[
    #image("{{series_product_image}}", width: 5cm)
]`;
    $('#latex_code').val(defaultCode);
});

// Compile
$('#btnCompile').click(function() {
    const code = $('#latex_code').val();
    sendAjax('compile', { latex_code: code }, function(res) {
        // Update iframe
        const iframe = `<iframe src="${res.pdf_url}?t=${new Date().getTime()}"></iframe>`;
        $('#iframeContainer').html(iframe);
        $('#previewStatus').text('Compiled').removeClass('bg-secondary').addClass('bg-success');
    });
});

// Save Template
$('#btnSaveTemplate').click(function() {
    const data = {
        template_id: $('#template_id').val(),
        title: $('#title').val(),
        description: $('#description').val(),
        latex_code: $('#latex_code').val()
    };
    sendAjax('save_template', data, function(res) {
        $('#template_id').val(res.template_id);
        alert('Template saved! ID: ' + res.template_id);
        // Reload page to see in table (or could dynamically add row)
        location.reload(); 
    });
});

// Save PDF
$('#btnSavePdf').click(function() {
    const id = $('#template_id').val();
    if (!id) {
        alert('Please Save Template first.');
        return;
    }
    const code = $('#latex_code').val();
    sendAjax('save_pdf', { template_id: id, latex_code: code }, function(res) {
        alert('PDF Saved permanently!');
        // Update iframe just in case
        const iframe = `<iframe src="${res.pdf_url}?t=${new Date().getTime()}"></iframe>`;
        $('#iframeContainer').html(iframe);
        location.reload(); // To update download link in table
    });
});

// Delete
function deleteTemplate(id) {
    if (!confirm('Are you sure you want to delete this template?')) return;
    
    $.post('typst_templating.php', { action: 'delete_template', template_id: id }, function(res) {
        if (res.success) {
            $('#row-' + id).remove();
        } else {
            alert('Error deleting: ' + res.error);
        }
    }, 'json');
}
</script>

</body>
</html>

<?php
/**
 * HOW TO TEST
 * -----------------------------------------------------------------------------
 * 1. DATABASE SETUP
 *    Ensure you have a MySQL database (e.g., `latex_db`).
 *    Run this SQL to create the table:
 * 
 *    CREATE TABLE IF NOT EXISTS latex_templates (
 *      id INT AUTO_INCREMENT PRIMARY KEY,
 *      title VARCHAR(255) NOT NULL,
 *      description TEXT NULL,
 *      latex_code LONGTEXT NOT NULL,
 *      created_at DATETIME NOT NULL,
 *      updated_at DATETIME NOT NULL,
 *      last_pdf_path VARCHAR(500) NULL,
 *      last_pdf_generated_at DATETIME NULL
 *    );
 * 
 *    (Optional)
 *    CREATE TABLE IF NOT EXISTS latex_exports (
 *      id INT AUTO_INCREMENT PRIMARY KEY,
 *      template_id INT NOT NULL,
 *      pdf_path VARCHAR(500) NOT NULL,
 *      generated_at DATETIME NOT NULL
 *    );
 * 
 * 2. CONFIGURATION
 *    - Open this file `latex_templating.php`.
 *    - Edit `DB_NAME`, `DB_USER`, `DB_PASS` at the top.
 *    - Edit `PDFLATEX_BINARY` if `pdflatex` is not in your system PATH.
 * 
 * 3. FOLDERS
 *    - The script attempts to create `storage/latex_temp` and `storage/latex_pdfs`.
 *    - Ensure the parent folder is writable by the web server (e.g., www-data).
 * 
 * 4. TESTING STEPS
 *    a. Open `latex_templating.php` in your browser.
 *    b. The "Saved Templates" list should show "Sample LaTeX Template" (seeded automatically).
 *    c. Click "Load" on that sample.
 *    d. Click "Compile LaTeX". Wait for the PDF to appear in the right pane.
 *    e. Modify the LaTeX code (e.g., change "Voltage" to "Max Voltage").
 *    f. Click "Save Compile". The "Updated At" time in the table should change.
 *    g. Click "Save PDF". A success message should appear, and a "Download PDF" button 
 *       should appear in the table row (after refresh).
 *    h. Click "New Template", type a title, click chips to insert variables, compile, and save.
 * -----------------------------------------------------------------------------
 */
?>
