
<?php
// =========================================================
// GUIDANCE RESOURCES
// File: student/guidance_resources.php
// =========================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireLogin();
requireRole('student');

$activePage = 'guidance_resources';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ---------------------------------------------------------
// DATABASE CONNECTION
// ---------------------------------------------------------
$db = null;

if (isset($conn) && $conn instanceof mysqli) {
    $db = $conn;
} elseif (isset($mysqli) && $mysqli instanceof mysqli) {
    $db = $mysqli;
} elseif (isset($connection) && $connection instanceof mysqli) {
    $db = $connection;
}

if (!$db) {
    die('Database connection unavailable.');
}

// ---------------------------------------------------------
// HELPER
// ---------------------------------------------------------
function guidanceResourceEscape($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// ---------------------------------------------------------
// FETCH PUBLISHED RESOURCES
// ---------------------------------------------------------
$resources = [];

$stmt = $db->prepare("
    SELECT
        resource_id,
        title,
        category,
        resource_type,
        description,
        content,
        file_path,
        resource_url,
        thumbnail,
        created_at
    FROM guidance_resources
    WHERE status = 'published'
    ORDER BY created_at DESC
");

if (!$stmt) {
    die('Unable to load guidance resources.');
}

$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $resources[] = $row;
}

$stmt->close();

// ---------------------------------------------------------
// CATEGORIES
// ---------------------------------------------------------
$categories = [];

foreach ($resources as $resource) {
    if (!empty($resource['category'])) {
        $categories[] = $resource['category'];
    }
}

$categories = array_values(array_unique($categories));
sort($categories);

// ---------------------------------------------------------
// LAYOUT
// ---------------------------------------------------------
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
include __DIR__ . '/../includes/navbar.php';
?>

<div class="main-wrapper">
    <div class="page-content">

        <!-- PAGE HEADER -->
        <div class="page-title">
            <h1>Guidance Resources</h1>

            <p class="page-subtitle">
                Explore helpful materials designed to support your
                academic, personal, emotional, and career development.
            </p>
        </div>

        <!-- INTRO -->
        <div class="resource-intro-card">

            <div class="resource-intro-content">

                <div class="resource-intro-icon">
                    <i class="fas fa-book-open"></i>
                </div>

                <div>
                    <h2>Explore, Learn, and Grow</h2>

                    <p>
                        Access educational materials, practical guides,
                        and helpful resources to support your journey
                        as a student.
                    </p>
                </div>

            </div>

        </div>

        <!-- SEARCH AND FILTER -->
        <div class="resource-toolbar">

            <div class="resource-search">

                <i class="fas fa-search"></i>

                <input
                    type="search"
                    id="resourceSearch"
                    placeholder="Search resources..."
                >

            </div>

            <div class="resource-filter">

                <select id="categoryFilter">

                    <option value="all">
                        All Categories
                    </option>

                    <?php foreach ($categories as $category): ?>

                        <option value="<?= guidanceResourceEscape($category) ?>">
                            <?= guidanceResourceEscape($category) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

        </div>

        <!-- CATEGORY CHIPS -->
        <div class="resource-category-list">

            <button
                type="button"
                class="resource-category-chip active"
                data-category="all"
            >
                All Resources
            </button>

            <?php foreach ($categories as $category): ?>

                <button
                    type="button"
                    class="resource-category-chip"
                    data-category="<?= guidanceResourceEscape($category) ?>"
                >
                    <?= guidanceResourceEscape($category) ?>
                </button>

            <?php endforeach; ?>

        </div>

        <!-- RESOURCE COUNT -->
        <div class="resource-section-heading">

            <div>
                <h2>Available Resources</h2>

                <p>
                    Browse resources available from the Guidance Office.
                </p>
            </div>

            <div class="resource-count" id="resourceCount">
                <?= count($resources) ?> resources
            </div>

        </div>

        <!-- RESOURCE GRID -->
        <div class="resource-grid" id="resourceGrid">

            <?php if (empty($resources)): ?>

                <div class="resource-empty-state">

                    <div class="resource-empty-icon">
                        <i class="fas fa-book"></i>
                    </div>

                    <h3>No Resources Available</h3>

                    <p>
                        Guidance resources will appear here once
                        they are published.
                    </p>

                </div>

            <?php else: ?>

                <?php foreach ($resources as $resource): ?>

                    <?php
                    $type = strtolower(
                        trim($resource['resource_type'] ?? 'article')
                    );

                    $icon = match ($type) {
                        'pdf' => 'fa-file-pdf',
                        'video' => 'fa-play-circle',
                        'external link' => 'fa-external-link-alt',
                        'infographic' => 'fa-image',
                        default => 'fa-book-open'
                    };

                    $typeClass = match ($type) {
                        'pdf' => 'pdf',
                        'video' => 'video',
                        'external link' => 'link',
                        'infographic' => 'image',
                        default => 'article'
                    };

                    $thumbnail = $resource['thumbnail'] ?? '';
                    ?>

                    <article
                        class="resource-card"
                        data-category="<?= guidanceResourceEscape($resource['category']) ?>"
                        data-title="<?= guidanceResourceEscape($resource['title']) ?>"
                        data-description="<?= guidanceResourceEscape($resource['description']) ?>"
                    >

                        <!-- THUMBNAIL -->
                        <div class="resource-card-cover">

                            <?php if ($thumbnail): ?>

                                <img
                                    src="<?= guidanceResourceEscape($thumbnail) ?>"
                                    alt="<?= guidanceResourceEscape($resource['title']) ?>"
                                >

                            <?php else: ?>

                                <div class="resource-cover-placeholder">

                                    <i class="fas <?= $icon ?>"></i>

                                </div>

                            <?php endif; ?>

                            <span class="resource-type-badge <?= $typeClass ?>">
                                <i class="fas <?= $icon ?>"></i>
                                <?= guidanceResourceEscape($resource['resource_type']) ?>
                            </span>

                        </div>

                        <!-- CARD CONTENT -->
                        <div class="resource-card-body">

                            <span class="resource-category-label">
                                <?= guidanceResourceEscape($resource['category']) ?>
                            </span>

                            <h3>
                                <?= guidanceResourceEscape($resource['title']) ?>
                            </h3>

                            <p class="resource-card-description">
                                <?= guidanceResourceEscape($resource['description']) ?>
                            </p>

                            <div class="resource-card-footer">

                                <?php if ($type === 'article'): ?>

                                    <button
                                        type="button"
                                        class="resource-action-button"
                                        onclick="openArticle(
                                            <?= json_encode(
                                                $resource['title'],
                                                JSON_HEX_TAG |
                                                JSON_HEX_APOS |
                                                JSON_HEX_QUOT |
                                                JSON_HEX_AMP
                                            ) ?>,
                                            <?= json_encode(
                                                $resource['content'] ?? '',
                                                JSON_HEX_TAG |
                                                JSON_HEX_APOS |
                                                JSON_HEX_QUOT |
                                                JSON_HEX_AMP
                                            ) ?>
                                        )"
                                    >
                                        Read Article
                                        <i class="fas fa-arrow-right"></i>
                                    </button>

                                <?php elseif ($type === 'pdf'): ?>

                                    <?php if (!empty($resource['file_path'])): ?>

                                        <a
                                            href="<?= guidanceResourceEscape($resource['file_path']) ?>"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="resource-action-button"
                                        >
                                            View PDF
                                            <i class="fas fa-arrow-right"></i>
                                        </a>

                                    <?php else: ?>

                                        <span class="resource-unavailable">
                                            File unavailable
                                        </span>

                                    <?php endif; ?>

                                <?php elseif ($type === 'video'): ?>

                                    <?php if (!empty($resource['resource_url'])): ?>

                                        <a
                                            href="<?= guidanceResourceEscape($resource['resource_url']) ?>"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="resource-action-button"
                                        >
                                            Watch Video
                                            <i class="fas fa-arrow-right"></i>
                                        </a>

                                    <?php else: ?>

                                        <span class="resource-unavailable">
                                            Video unavailable
                                        </span>

                                    <?php endif; ?>

                                <?php elseif ($type === 'external link'): ?>

                                    <?php if (!empty($resource['resource_url'])): ?>

                                        <a
                                            href="<?= guidanceResourceEscape($resource['resource_url']) ?>"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="resource-action-button"
                                        >
                                            Open Resource
                                            <i class="fas fa-arrow-right"></i>
                                        </a>

                                    <?php else: ?>

                                        <span class="resource-unavailable">
                                            Link unavailable
                                        </span>

                                    <?php endif; ?>

                                <?php elseif ($type === 'infographic'): ?>

                                    <?php if (!empty($resource['file_path'])): ?>

                                        <a
                                            href="<?= guidanceResourceEscape($resource['file_path']) ?>"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="resource-action-button"
                                        >
                                            View Infographic
                                            <i class="fas fa-arrow-right"></i>
                                        </a>

                                    <?php else: ?>

                                        <span class="resource-unavailable">
                                            Image unavailable
                                        </span>

                                    <?php endif; ?>

                                <?php else: ?>

                                    <span class="resource-unavailable">
                                        Unsupported resource type
                                    </span>

                                <?php endif; ?>

                            </div>

                        </div>

                    </article>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>

        <!-- NO SEARCH RESULTS -->
        <div
            id="noResourceResults"
            class="resource-empty-state"
            style="display:none;"
        >

            <div class="resource-empty-icon">
                <i class="fas fa-search"></i>
            </div>

            <h3>No Matching Resources</h3>

            <p>
                Try changing your search or selecting another category.
            </p>

        </div>

    </div>
</div>

<!-- ARTICLE MODAL -->
<div id="articleModal" class="resource-modal">

    <div class="resource-modal-box">

        <div class="resource-modal-header">

            <div>
                <span class="resource-modal-label">
                    GUIDANCE RESOURCE
                </span>

                <h2 id="articleModalTitle"></h2>
            </div>

            <button
                type="button"
                class="resource-modal-close"
                onclick="closeArticle()"
                aria-label="Close article"
            >
                &times;
            </button>

        </div>

        <div class="resource-modal-body">

            <div
                id="articleModalContent"
                class="resource-article-content"
            ></div>

        </div>

    </div>

</div>

<style>
/* =========================================================
   GUIDANCE RESOURCES
========================================================= */

.resource-intro-card {
    background:linear-gradient(135deg,#eaf5ee,#f6fbf8);
    border:1px solid #dcece2;
    border-radius:16px;
    padding:25px;
    margin-bottom:25px;
}

.resource-intro-content {
    display:flex;
    align-items:center;
    gap:20px;
}

.resource-intro-icon {
    width:65px;
    height:65px;
    min-width:65px;
    display:flex;
    align-items:center;
    justify-content:center;
    background:#d5eadc;
    color:#287a4b;
    border-radius:16px;
    font-size:25px;
}

.resource-intro-card h2 {
    margin:0 0 8px;
    font-size:21px;
    color:#245b3d;
}

.resource-intro-card p {
    margin:0;
    color:#53675c;
    line-height:1.6;
}

/* SEARCH */

.resource-toolbar {
    display:flex;
    gap:15px;
    margin-bottom:20px;
    flex-wrap:wrap;
}

.resource-search {
    position:relative;
    flex:1;
    min-width:250px;
}

.resource-search i {
    position:absolute;
    left:15px;
    top:50%;
    transform:translateY(-50%);
    color:#888;
}

.resource-search input {
    width:100%;
    padding:13px 15px 13px 43px;
    border:1px solid #ddd;
    border-radius:10px;
    font:inherit;
    background:#fff;
    box-sizing:border-box;
}

.resource-search input:focus,
.resource-filter select:focus {
    outline:none;
    border-color:#198754;
    box-shadow:0 0 0 3px rgba(25,135,84,.10);
}

.resource-filter select {
    min-width:200px;
    padding:13px;
    border:1px solid #ddd;
    border-radius:10px;
    background:#fff;
    font:inherit;
}

/* CATEGORY */

.resource-category-list {
    display:flex;
    gap:10px;
    flex-wrap:wrap;
    margin-bottom:30px;
}

.resource-category-chip {
    border:1px solid #ddd;
    background:#fff;
    color:#555;
    border-radius:30px;
    padding:9px 16px;
    font-size:13px;
    font-weight:600;
    cursor:pointer;
    transition:.2s;
}

.resource-category-chip:hover {
    border-color:#198754;
    color:#198754;
}

.resource-category-chip.active {
    background:#198754;
    border-color:#198754;
    color:white;
}

/* SECTION */

.resource-section-heading {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:15px;
    margin-bottom:20px;
}

.resource-section-heading h2 {
    margin:0 0 5px;
    font-size:22px;
}

.resource-section-heading p {
    margin:0;
    color:#777;
    font-size:14px;
}

.resource-count {
    color:#777;
    font-size:13px;
    white-space:nowrap;
}

/* GRID */

.resource-grid {
    display:grid;
    grid-template-columns:repeat(auto-fill,minmax(280px,1fr));
    gap:22px;
}

/* CARD */

.resource-card {
    background:#fff;
    border:1px solid #e8e8e8;
    border-radius:14px;
    overflow:hidden;
    display:flex;
    flex-direction:column;
    transition:transform .2s,box-shadow .2s;
}

.resource-card:hover {
    transform:translateY(-3px);
    box-shadow:0 8px 25px rgba(0,0,0,.06);
}

.resource-card-cover {
    height:180px;
    position:relative;
    background:#f3f6f4;
    overflow:hidden;
}

.resource-card-cover img {
    width:100%;
    height:100%;
    object-fit:cover;
}

.resource-cover-placeholder {
    width:100%;
    height:100%;
    display:flex;
    align-items:center;
    justify-content:center;
    background:linear-gradient(135deg,#e8f4ec,#f4f8f5);
    color:#4a9568;
    font-size:48px;
}

.resource-type-badge {
    position:absolute;
    top:12px;
    left:12px;
    display:inline-flex;
    align-items:center;
    gap:7px;
    padding:7px 11px;
    border-radius:30px;
    font-size:11px;
    font-weight:700;
    background:#fff;
    color:#555;
    box-shadow:0 2px 8px rgba(0,0,0,.08);
}

.resource-type-badge.pdf {
    color:#c0392b;
}

.resource-type-badge.video {
    color:#6c63c5;
}

.resource-type-badge.link {
    color:#2471a3;
}

.resource-type-badge.image {
    color:#16856b;
}

/* CARD BODY */

.resource-card-body {
    padding:20px;
    display:flex;
    flex-direction:column;
    flex:1;
}

.resource-category-label {
    color:#198754;
    font-size:12px;
    font-weight:700;
    text-transform:uppercase;
    letter-spacing:.5px;
    margin-bottom:10px;
}

.resource-card-body h3 {
    margin:0 0 12px;
    font-size:18px;
    line-height:1.4;
    color:#2c3330;
}

.resource-card-description {
    color:#737373;
    font-size:14px;
    line-height:1.65;
    margin:0 0 20px;
    flex:1;
}

.resource-card-footer {
    border-top:1px solid #eee;
    padding-top:15px;
}

.resource-action-button {
    display:inline-flex;
    align-items:center;
    justify-content:space-between;
    gap:12px;
    width:100%;
    text-decoration:none;
    color:#198754;
    font-weight:700;
    font-size:14px;
    background:none;
    border:none;
    padding:0;
    cursor:pointer;
}

.resource-action-button:hover {
    color:#12663e;
}

.resource-unavailable {
    font-size:13px;
    color:#999;
}

/* EMPTY */

.resource-empty-state {
    text-align:center;
    padding:60px 20px;
    background:#fff;
    border:1px solid #eee;
    border-radius:14px;
}

.resource-empty-icon {
    font-size:45px;
    color:#b5c9bd;
    margin-bottom:20px;
}

.resource-empty-state h3 {
    margin:0 0 10px;
    color:#444;
}

.resource-empty-state p {
    color:#777;
    margin:0;
}

/* MODAL */

.resource-modal {
    display:none;
    position:fixed;
    inset:0;
    z-index:99999;
    background:rgba(20,30,25,.55);
    padding:20px;
    overflow-y:auto;
}

.resource-modal-box {
    max-width:850px;
    margin:40px auto;
    background:#fff;
    border-radius:16px;
    overflow:hidden;
    box-shadow:0 15px 50px rgba(0,0,0,.2);
}

.resource-modal-header {
    display:flex;
    justify-content:space-between;
    align-items:flex-start;
    gap:20px;
    padding:25px;
    border-bottom:1px solid #eee;
}

.resource-modal-label {
    color:#198754;
    font-weight:700;
    font-size:11px;
    letter-spacing:1px;
}

.resource-modal-header h2 {
    margin:10px 0 0;
    font-size:24px;
    line-height:1.4;
}

.resource-modal-close {
    width:40px;
    height:40px;
    border:none;
    border-radius:50%;
    background:#f3f3f3;
    font-size:25px;
    cursor:pointer;
    flex-shrink:0;
}

.resource-modal-close:hover {
    background:#e8e8e8;
}

.resource-modal-body {
    padding:30px;
}

.resource-article-content {
    font-size:15px;
    line-height:1.9;
    color:#444;
    white-space:pre-wrap;
    overflow-wrap:anywhere;
}

body.resource-modal-open {
    overflow:hidden;
}

/* RESPONSIVE */

@media(max-width:768px) {

    .resource-toolbar {
        flex-direction:column;
    }

    .resource-filter select {
        width:100%;
    }

    .resource-section-heading {
        align-items:flex-start;
        flex-direction:column;
    }

    .resource-grid {
        grid-template-columns:1fr;
    }

    .resource-intro-content {
        align-items:flex-start;
    }

    .resource-intro-icon {
        width:50px;
        height:50px;
        min-width:50px;
        font-size:20px;
    }

    .resource-modal-box {
        margin:10px auto;
    }

    .resource-modal-body {
        padding:20px;
    }

    .resource-modal-header {
        padding:20px;
    }

    .resource-modal-header h2 {
        font-size:20px;
    }
}
</style>

<script>
// =========================================================
// RESOURCE SEARCH AND FILTER
// =========================================================

const resourceSearch = document.getElementById('resourceSearch');
const categoryFilter = document.getElementById('categoryFilter');
const categoryChips = document.querySelectorAll('.resource-category-chip');
const resourceCards = document.querySelectorAll('.resource-card');
const noResourceResults = document.getElementById('noResourceResults');
const resourceCount = document.getElementById('resourceCount');

let activeCategory = 'all';

function filterResources() {

    const searchValue = resourceSearch.value.toLowerCase().trim();
    const selectedCategory = categoryFilter.value;

    if (selectedCategory !== 'all') {
        activeCategory = selectedCategory;
    }

    let visibleCount = 0;

    resourceCards.forEach(card => {

        const title = (card.dataset.title || '').toLowerCase();
        const description = (card.dataset.description || '').toLowerCase();
        const category = card.dataset.category || '';

        const matchesSearch =
            title.includes(searchValue) ||
            description.includes(searchValue) ||
            category.toLowerCase().includes(searchValue);

        const matchesCategory =
            activeCategory === 'all' ||
            category === activeCategory;

        const visible = matchesSearch && matchesCategory;

        card.style.display = visible ? 'flex' : 'none';

        if (visible) {
            visibleCount++;
        }
    });

    noResourceResults.style.display =
        visibleCount === 0 ? 'block' : 'none';

    resourceCount.textContent =
        visibleCount + (visibleCount === 1 ? ' resource' : ' resources');
}

resourceSearch.addEventListener('input', filterResources);

categoryFilter.addEventListener('change', function() {

    activeCategory = this.value;

    categoryChips.forEach(chip => {
        chip.classList.toggle(
            'active',
            chip.dataset.category === activeCategory
        );
    });

    filterResources();
});

categoryChips.forEach(chip => {

    chip.addEventListener('click', function() {

        activeCategory = this.dataset.category;

        categoryFilter.value = activeCategory;

        categoryChips.forEach(item => {
            item.classList.toggle('active', item === this);
        });

        filterResources();
    });
});

// =========================================================
// ARTICLE MODAL
// =========================================================

function openArticle(title, content) {

    document.getElementById('articleModalTitle').textContent = title;

    document.getElementById('articleModalContent').textContent = content;

    document.getElementById('articleModal').style.display = 'block';

    document.body.classList.add('resource-modal-open');
}

function closeArticle() {

    document.getElementById('articleModal').style.display = 'none';

    document.body.classList.remove('resource-modal-open');
}

document.getElementById('articleModal').addEventListener(
    'click',
    function(event) {

        if (event.target === this) {
            closeArticle();
        }
    }
);

document.addEventListener('keydown', function(event) {

    if (event.key === 'Escape') {
        closeArticle();
    }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
