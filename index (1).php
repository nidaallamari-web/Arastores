<?php
// إزالة فحص وتسجيل الجلسة لجعله متاحًا للعامة

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer-when-downgrade');

$displayName = 'مستخدم';
$products = [];
$categories = [];
$userId = 0; 

// ***************************************************************
// دالة مساعدة موحدة لإنشاء استعلامات جلب المنتجات
// ***************************************************************
function buildProductQuery($conn, $limit = 8, $orderBy = 'p.created_at DESC', $whereExtra = '', $isAllProducts = false, $offset = 0, $params = []) {
    
    $selectFields = [
        'p.product_id AS id',
        'p.name',
        'p.base_price', 
        'p.description', 
        'p.category_id',
        'p.product_number',
        'p.created_at',
        'p.base_price AS wholesale_price', 
        'p.base_price AS retail_price',
    ];

    $whereClause = "WHERE 1=1 " . $whereExtra;
    
    $limitClause = $isAllProducts ? "LIMIT ? OFFSET ?" : "LIMIT $limit";

    $sql = "
        SELECT 
            " . implode(', ', $selectFields) . ",
            -- جلب الصورة الرئيسية
            (SELECT psi.image_url FROM product_sub_images psi 
             WHERE psi.product_id = p.product_id 
             ORDER BY psi.sort_order ASC LIMIT 1) AS image_url,
            
            -- جلب المقاسات المتاحة
            GROUP_CONCAT(DISTINCT pv.size ORDER BY pv.size ASC SEPARATOR ', ') AS available_sizes,
            
            -- جلب الكمية الإجمالية للمخزون
            COALESCE(SUM(pv.quantity), 0) AS total_quantity

        FROM products p
        LEFT JOIN product_variants pv ON p.product_id = pv.product_id
        
        $whereClause
        
        GROUP BY p.product_id
        ORDER BY $orderBy
        $limitClause
    ";
    
    return ["sql" => $sql, "params" => $params];
}


try {
    require_once __DIR__ . '/db_config/db.php';
    
    if (!isset($conn) || !$conn) {
        $pdoOptions = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4" 
        ];
        if (isset($pdo) && $pdo instanceof PDO) { $conn = $pdo; } 
        elseif (defined('DB_HOST') && defined('DB_NAME') && defined('DB_USER') && defined('DB_PASS')) {
            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME);
            $conn = new PDO($dsn, DB_USER, DB_PASS, $pdoOptions);
        } else {
            throw new Exception('تعذر تهيئة الاتصال بقاعدة البيانات ($conn)');
        }
    }
    
    // جلب الفئات
    try {
        $stmt = $conn->prepare('SELECT id, name FROM categories ORDER BY name');
        $stmt->execute();
        $categories = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        $categories = [];
    }

    $searchTerm = $_GET['search'] ?? '';
    $categoryFilter = $_GET['category'] ?? '';
    
    $productsPerPage = 25;
    $currentPage = (int)($_GET['page'] ?? 1);
    if ($currentPage < 1) $currentPage = 1;
    $offset = ($currentPage - 1) * $productsPerPage;
    
    $latestProducts = [];
    $popularProducts = [];
    $clothingProducts = [];
    $allProducts = [];

    // 1. المنتوجات الجديدة (يجب أن يعمل الآن)
    $qLatest = buildProductQuery($conn, 8, 'p.created_at DESC');
    $stmtLatest = $conn->prepare($qLatest['sql']);
    $stmtLatest->execute($qLatest['params']);
    $latestProducts = $stmtLatest->fetchAll(PDO::FETCH_ASSOC);

    // 2. الأكثر مبيعاً (محاكاة عشوائية)
    $qPopular = buildProductQuery($conn, 8, 'RAND()');
    $stmtPopular = $conn->prepare($qPopular['sql']);
    $stmtPopular->execute($qPopular['params']);
    $popularProducts = $stmtPopular->fetchAll(PDO::FETCH_ASSOC);

    // 3. آخر ما وصل من الملابس (محاكاة: يفترض أن ID الملابس هو 3)
    $clothingCatId = 3; 
    $qClothing = buildProductQuery($conn, 8, 'p.created_at DESC', "AND p.category_id = {$clothingCatId}");
    $stmtClothing = $conn->prepare($qClothing['sql']);
    $stmtClothing->execute($qClothing['params']);
    $clothingProducts = $stmtClothing->fetchAll(PDO::FETCH_ASSOC);
    
    // START: جلب بيانات قسم "جميع المنتوجات" (مع التصفح)
    
    $whereExtra = '';
    $params = [];
    
    if (!empty($searchTerm)) {
        $whereExtra .= ' AND (p.name LIKE ? OR p.description LIKE ?)';
        $searchParam = '%' . $searchTerm . '%';
        $params[] = $searchParam;
        $params[] = $searchParam;
    }
    
    if (!empty($categoryFilter) && is_numeric($categoryFilter)) {
        $whereExtra .= ' AND p.category_id = ?';
        $params[] = $categoryFilter;
    }

    // جلب العدد الكلي للصفحات (للتصفح)
    $countSql = "
        SELECT COUNT(DISTINCT p.product_id)
        FROM products p
        WHERE 1=1 $whereExtra
    ";
    $countStmt = $conn->prepare($countSql);
    $countStmt->execute($params);
    $totalProducts = $countStmt->fetchColumn();
    $totalPages = ceil($totalProducts / $productsPerPage);
    
    // جلب المنتجات الفعلية (لصفحة جميع المنتجات)
    $qAll = buildProductQuery($conn, $productsPerPage, 'p.product_id DESC', $whereExtra, true, $offset, $params);
    
    $sql = $qAll['sql'];
    $params = $qAll['params'];
    
    // إضافة المتغيرات الخاصة بـ LIMIT و OFFSET
    $params[] = $productsPerPage;
    $params[] = $offset;
            
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $allProducts = $stmt->fetchAll(PDO::FETCH_ASSOC); 
    // END: جلب بيانات قسم "جميع المنتوجات"
    
} catch (Throwable $e) {
    error_log("DB Error in main page: " . $e->getMessage());
    $displayName = 'مستخدم';
    $allProducts = [];
    $latestProducts = [];
    $popularProducts = [];
    $clothingProducts = [];
    $categories = [];
    $totalProducts = 0;
    $totalPages = 0;
}

function safeGet($array, $key, $default = '') {
    return isset($array[$key]) && $array[$key] !== null ? $array[$key] : $default;
}

function safeNumber($value, $decimals = 2) {
    if ($value === null || $value === '') return '0.00';
    return number_format((float)$value, $decimals);
}

// دالة مكررة لعرض بطاقات المنتج في الأقسام الأفقية (مُعدَّلة)
function renderProductCard($product) {
    $productId = safeGet($product, 'id');
    $productName = safeGet($product, 'name', 'منتج بلا اسم');
    $wholesalePrice = safeGet($product, 'wholesale_price'); 
    $retailPrice = safeGet($product, 'retail_price');
    $imageUrl = safeGet($product, 'image_url'); 
    
    $rating = 4.4; 
    $reviews = 25; 
    $deliveryType = 'إكسبرس';
    
    $discount = 0; 
    if ($wholesalePrice > 0 && $retailPrice > $wholesalePrice) {
        $discount = round((($retailPrice - $wholesalePrice) / $retailPrice) * 100);
    } elseif ($wholesalePrice > 0) {
        $retailPrice = $wholesalePrice;
    }
    
    $availableSizes = safeGet($product, 'available_sizes', 'N/A');
    $totalQuantity = safeGet($product, 'total_quantity', 0);
    
    ?>
    <div class="product-card bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden flex flex-col flex-shrink-0">
        <a href="/product/<?php echo $productId; ?>" class="w-full relative p-2">
            <div class="w-full aspect-square bg-gray-100 rounded-lg relative overflow-hidden">
                <button class="absolute top-2 right-2 z-10 p-1 rounded-full bg-white text-gray-400 hover:text-red-500 transition-colors">
                    <i class="fa-regular fa-heart"></i>
                </button>
                <?php if (!empty($imageUrl)): ?>
                <img 
                    src="<?php echo htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8'); ?>" 
                    alt="<?php echo htmlspecialchars($productName, ENT_QUOTES, 'UTF-8'); ?>"
                    class="w-full h-full object-cover"
                    onerror="this.parentElement.innerHTML='<div class=\'w-full h-full bg-gray-200 flex items-center justify-center\'><i class=\'fa-solid fa-image text-4xl text-gray-400\'></i></div><button class=\'absolute top-2 right-2 z-10 p-1 rounded-full bg-white text-gray-400 hover:text-red-500 transition-colors\'><i class=\'fa-regular fa-heart\'></i></button>'"
                >
                <?php else: ?>
                <div class="w-full h-full bg-gray-200 flex items-center justify-center">
                    <i class="fa-solid fa-image text-4xl text-gray-400"></i>
                </div>
                <?php endif; ?>
            </div>
        </a>
        
        <div class="px-2 py-1 flex flex-col flex-1">
            <div class="flex flex-col gap-y-1">
                <h3 class="font-normal text-gray-900 text-sm line-clamp-2 leading-tight">
                    <?php echo htmlspecialchars($productName, ENT_QUOTES, 'UTF-8'); ?>
                </h3>
                
                <div class="flex items-center text-xs text-gray-600 gap-1">
                    <i class="fa-solid fa-star text-yellow-400 text-xs"></i>
                    <span class="font-semibold text-gray-900"><?php echo safeNumber($rating, 1); ?></span>
                    <span class="text-xs text-gray-500">(<?php echo $reviews; ?>)</span>
                </div>
                
                <div class="flex items-center justify-start gap-1">
                    <span class="text-lg font-bold text-gray-900">
                        <?php echo safeNumber($wholesalePrice, 0); ?> دج
                    </span>
                    <?php if ($wholesalePrice != $retailPrice): ?>
                    <span class="text-sm text-gray-400 line-through">
                        <?php echo safeNumber($retailPrice, 0); ?> دج
                    </span>
                    <span class="text-sm text-orange-600 font-bold">
                        <?php echo $discount; ?>%
                    </span>
                    <?php endif; ?>
                </div>
                
            </div>

            <div class="mt-2 flex flex-col gap-y-1">
                <div class="text-[10px] text-left">
                    <?php if ($deliveryType == 'إكسبرس'): ?>
                    <div class="inline-block bg-yellow-400 text-black font-bold px-2 py-0.5 rounded-md">
                        <i class="fa-solid fa-bolt ml-1"></i>
                        إكسبرس
                    </div>
                    <?php else: ?>
                    <div class="inline-block bg-orange-100 text-orange-700 font-bold px-2 py-0.5 rounded-md">
                        <i class="fa-solid fa-earth-americas ml-1"></i>
                        توصيل عالمي
                    </div>
                    <?php endif; ?>
                </div>
                
                <form action="/new/" method="POST" class="w-full">
                    <input type="hidden" name="product_id" value="<?php echo htmlspecialchars($productId, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="product_name" value="<?php echo htmlspecialchars($productName, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="wholesale_price" value="<?php echo htmlspecialchars($wholesalePrice, ENT_QUOTES, 'UTF-8'); ?>">
                    
                    <button 
                        type="submit" 
                        class="w-full py-2 px-3 rounded-lg text-sm transition-colors text-white text-center"
                        style="background-color:#f97316; transition: background-color 0.2s ease;"
                        onmouseover="this.style.backgroundColor='#ea580c'"
                        onmouseout="this.style.backgroundColor='#f97316'"
                    >
                        <i class="fa-solid fa-cart-plus mr-1"></i>
                        إضافة لسلة 
                    </button>
                </form>
            </div>
        </div>
    </div>
    <?php
}

?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>المنتجات - السوق الجزائري</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@300;400;600;700&display=swap" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
  <style>
    body { font-family: 'Cairo', sans-serif; background-color: #ffffff; }
    
    @media (min-width: 1024px) { .main-content { margin-right: 256px; } }
    .product-card {
        transition: all 0.3s ease;
        cursor: pointer;
    }
    .product-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 10px 25px rgba(0,0,0,0.1);
    }
    .pagination-link {
        transition: all 0.2s ease;
    }
    .pagination-link.active {
        background-color: #f97316; 
        color: white;
    }
    .line-clamp-2 {
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .no-scrollbar::-webkit-scrollbar {
        display: none;
    }
    .no-scrollbar {
        -ms-overflow-style: none;
        scrollbar-width: none;
    }
    .carousel-image {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: none;
      transition: opacity 0.5s ease-in-out;
      opacity: 0;
    }
    .carousel-image.active {
      display: block;
      opacity: 1;
    }
    .carousel-dots .dot {
      width: 8px;
      height: 8px;
      background-color: #ccc;
      border-radius: 50%;
      cursor: pointer;
      transition: background-color 0.3s ease;
    }
    .carousel-dots .dot.active {
      background-color: #f97316; 
    }
    .search-icon-bg {
        background-color: #f97316; /* orange-600 */
        color: white;
        width: 36px; /* حجم مناسب */
        height: 36px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 50%; /* لجعلها دائرية */
        position: absolute;
        left: 2px; /* مسافة بسيطة من اليسار */
        top: 50%;
        transform: translateY(-50%);
        z-index: 10;
        cursor: pointer;
        transition: background-color 0.2s ease;
    }
    /* إضافة نمط لتمكين التمرير الأفقي مع حافة صغيرة بين البطاقات */
    .horizontal-scroll-container {
        display: flex;
        overflow-x: auto;
        gap: 12px; /* المسافة بين البطاقات */
        padding-bottom: 1rem; /* مسافة للمحافظة على الظل السفلي للبطاقات */
    }
    .horizontal-scroll-container .product-card {
        width: 180px; 
        flex-shrink: 0;
    }
    /* تأكد من أن البطاقات لديها عرض ثابت على الأجهزة الكبيرة داخل قسم التمرير الأفقي */
    @media (min-width: 1024px) {
        .horizontal-scroll-container .product-card {
            width: 250px; 
        }
    }
    @media (max-width: 640px) {
        .horizontal-scroll-container .product-card {
            width: 180px; 
        }
    }
  </style>
</head>
<body class="bg-white overflow-y-auto">
  <div class="flex flex-col min-h-screen bg-white">
    <?php 
    if (file_exists('sidebar.php')) {
        include 'sidebar.php'; 
    } else {
        echo '<div class="w-64 bg-white border-r border-gray-200 hidden lg:block"><div class="p-4 text-center text-gray-500">الشريط الجانبي غير متاح</div></div>';
    }
    ?>
    <div class="flex-1 flex flex-col overflow-hidden">
      <header class="bg-orange-600 sticky top-0 z-30 shadow-md">
        <div class="px-4 py-3 flex items-center justify-between">
          
          <div class="flex items-center">
            <img src="https://ara-stores.com/uploads/images/logo.png" alt="Logo" class="h-10 w-auto lg:h-12">
          </div>
          
          <div class="flex items-center flex-1 mx-4 max-w-xl">
            <form method="GET" class="search-container flex items-center w-full">
              <div class="relative w-full">
                <input 
                  type="text" 
                  name="search" 
                  value="<?php echo htmlspecialchars($searchTerm, ENT_QUOTES, 'UTF-8'); ?>"
                  placeholder="البحث في المنتجات..."
                  class="w-full pl-12 pr-4 py-2 border-2 border-white rounded-full focus:ring-2 focus:ring-orange-800 focus:border-orange-800 transition-colors text-gray-800"
                >
                <div class="search-icon-bg">
                    <i class="fa-solid fa-search text-base"></i>
                </div>
              </div>
            </form>
          </div>
          
          <a href="/cart" class="text-white hover:text-orange-200 transition-colors ml-4 relative">
            <i class="fa-solid fa-shopping-cart text-2xl"></i>
            <span class="absolute top-0 right-0 -mt-2 -mr-2 bg-red-600 text-white text-xs rounded-full h-5 w-5 flex items-center justify-center border-2 border-orange-600" style="font-size: 10px;">
                0 
            </span>
          </a>

        </div>
      </header>

      <main class="flex-1 overflow-x-hidden">
        <div class="max-w-7xl mx-auto px-4 py-6 space-y-6 page-transition main-content">
          
          <section class="banner-carousel relative rounded-xl overflow-hidden shadow-sm h-40">
            <div class="carousel-images w-full h-full">
              <img src="https://ara-stores.com/uploads/images/banner1.png" alt="Banner 1" class="carousel-image active">
              <img src="https://ara-stores.com/uploads/images/banner2.png" alt="Banner 2" class="carousel-image">
            </div>
            <div class="carousel-dots absolute bottom-4 left-1/2 transform -translate-x-1/2 flex gap-2">
              <div class="dot active"></div>
              <div class="dot"></div>
            </div>
          </section>
          
          <section class="mt-6">
            <h2 class="text-xl font-bold text-gray-900 mb-4 text-center">تصفح حسب الفئة</h2>
            <div class="grid grid-cols-4 sm:grid-cols-4 md:grid-cols-8 lg:grid-cols-8 gap-4 text-center">
                <a href="?category=1" class="flex flex-col items-center gap-2">
                    <div class="w-16 h-16 rounded-full flex items-center justify-center text-white" style="background-color:#f97316">
                        <i class="fa-solid fa-couch text-2xl"></i>
                    </div>
                    <span class="text-xs font-semibold text-gray-700">أثاث منازل</span>
                </a>
                <a href="?category=2" class="flex flex-col items-center gap-2">
                    <div class="w-16 h-16 rounded-full flex items-center justify-center text-white" style="background-color:#f97316">
                        <i class="fa-solid fa-scissors text-2xl"></i>
                    </div>
                    <span class="text-xs font-semibold text-gray-700">أدوات حلاقة</span>
                </a>
                <a href="?category=3" class="flex flex-col items-center gap-2">
                    <div class="w-16 h-16 rounded-full flex items-center justify-center text-white" style="background-color:#f97316">
                        <i class="fa-solid fa-person text-2xl"></i>
                    </div>
                    <span class="text-xs font-semibold text-gray-700">ملابس رجال</span>
                </a>
                <a href="?category=4" class="flex flex-col items-center gap-2">
                    <div class="w-16 h-16 rounded-full flex items-center justify-center text-white" style="background-color:#f97316">
                        <i class="fa-solid fa-gift text-2xl"></i>
                    </div>
                    <span class="text-xs font-semibold text-gray-700">هدايا</span>
                </a>
                <a href="?category=5" class="flex flex-col items-center gap-2">
                    <div class="w-16 h-16 rounded-full flex items-center justify-center text-white" style="background-color:#f97316">
                        <i class="fa-solid fa-person-dress text-2xl"></i>
                    </div>
                    <span class="text-xs font-semibold text-gray-700">ملابس نسائية</span>
                </a>
                <a href="?category=6" class="flex flex-col items-center gap-2">
                    <div class="w-16 h-16 rounded-full flex items-center justify-center text-white" style="background-color:#f97316">
                        <i class="fa-solid fa-suitcase-rolling text-2xl"></i>
                    </div>
                    <span class="text-xs font-semibold text-gray-700">حقائب</span>
                </a>
                <a href="?category=7" class="flex flex-col items-center gap-2">
                    <div class="w-16 h-16 rounded-full flex items-center justify-center text-white" style="background-color:#f97316">
                        <i class="fa-solid fa-shoe-prints text-2xl"></i>
                    </div>
                    <span class="text-xs font-semibold text-gray-700">أحذية</span>
                </a>
                <a href="?category=8" class="flex flex-col items-center gap-2">
                    <div class="w-16 h-16 rounded-full flex items-center justify-center text-white" style="background-color:#f97316">
                        <i class="fa-solid fa-pencil text-2xl"></i>
                    </div>
                    <span class="text-xs font-semibold text-gray-700">أدوات مدرسية</span>
                </a>
            </div>
          </section>

          <section id="latest-products-section">
            <h2 class="text-xl font-bold text-gray-900 mb-4">المنتوجات الجديدة</h2>
            <?php if (!empty($latestProducts)): ?>
                <div class="horizontal-scroll-container no-scrollbar">
                    <?php foreach ($latestProducts as $product): ?>
                        <?php renderProductCard($product); ?>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="text-center py-6 text-gray-500 bg-white rounded-lg shadow-sm">لا توجد منتوجات جديدة متاحة حاليًا.</div>
            <?php endif; ?>
          </section>

          <section id="popular-products-section">
            <h2 class="text-xl font-bold text-gray-900 mb-4">الأكثر مبيعاً</h2>
            <?php if (!empty($popularProducts)): ?>
                <div class="horizontal-scroll-container no-scrollbar">
                    <?php foreach ($popularProducts as $product): ?>
                        <?php renderProductCard($product); ?>
                    <?php endforeach; ?>
                </div>
            <? else: ?>
                <div class="text-center py-6 text-gray-500 bg-white rounded-lg shadow-sm">لا توجد بيانات مبيعات لعرضها حاليًا.</div>
            <?php endif; ?>
          </section>

          <section id="clothing-products-section">
            <h2 class="text-xl font-bold text-gray-900 mb-4">آخر ما وصل من الملابس</h2>
            <?php if (!empty($clothingProducts)): ?>
                <div class="horizontal-scroll-container no-scrollbar">
                    <?php foreach ($clothingProducts as $product): ?>
                        <?php renderProductCard($product); ?>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="text-center py-6 text-gray-500 bg-white rounded-lg shadow-sm">لم يتم العثور على منتجات في تصنيف الملابس.</div>
            <?php endif; ?>
          </section>
          
          <section id="products-section">
            <h2 class="text-xl font-bold text-gray-900 mb-4">جميع المنتوجات</h2>
            <?php if (empty($allProducts)): ?>
              <div class="bg-white rounded-xl p-12 text-center shadow-sm border border-gray-100">
                <div class="w-24 h-24 mx-auto mb-4 bg-gray-100 rounded-full flex items-center justify-center">
                  <i class="fa-solid fa-box-open text-3xl text-gray-400"></i>
                </div>
                <h3 class="text-xl font-semibold text-gray-900 mb-2">لا توجد منتوجات</h3>
                <p class="text-gray-600 mb-4">لم يتم العثور على منتجات تطابق معايير البحث الخاصة بك</p>
                <a href="?" class="bg-orange-600 hover:bg-orange-700 text-white px-6 py-2 rounded-lg transition-colors inline-block">
                  عرض جميع المنتجات
                </a>
              </div>
            <?php else: ?>
              <div class="grid grid-cols-2 gap-3">
                <?php foreach ($allProducts as $product): ?>
                  <?php renderProductCard($product); ?>
                <?php endforeach; ?>
              </div>
              
              <?php if ($totalPages > 1): ?>
              <div class="flex justify-center items-center gap-2 mt-8">
                  <?php 
                    $params = $_GET;
                    unset($params['page']);
                    $queryString = http_build_query($params);
                  ?>
                  
                  <?php if ($currentPage < $totalPages): ?>
                      <a href="?page=<?php echo $currentPage + 1; ?>&<?php echo $queryString; ?>" class="pagination-link bg-orange-600 text-white px-6 py-3 rounded-lg hover:bg-orange-700 font-bold transition-colors shadow-lg">
                          إظهار المزيد من المنتوجات (صفحة <?php echo $currentPage + 1; ?>)
                          <i class="fa-solid fa-chevron-down mr-1"></i>
                      </a>
                  <?php else: ?>
                      <span class="text-gray-600 font-semibold mt-4">تم عرض جميع المنتوجات.</span>
                  <?php endif; ?>
              </div>
              <?php endif; ?>

            <?php endif; ?>
          </section>
        </div>
      </main>
    </div>
  </div>

  <?php 
  if (file_exists('footer.php')) {
      include 'footer.php'; 
  }
  ?>

  <script>
    function shareProduct(productId) {
      // إزالة الاعتماد على $userId في PHP لجعل وظيفة المشاركة عامة أو تركها لـ userId=0
      const shareUrl = window.location.origin + '/product-share.php?id=' + productId + '&ref=' + 0; 
      
      if (navigator.share) {
        navigator.share({
          title: 'منتج رائع من السوق الجزائري',
          url: shareUrl
        }).catch(err => console.log('Error sharing:', err));
      } else {
        if (navigator.clipboard) {
          navigator.clipboard.writeText(shareUrl).then(() => {
            alert('تم نسخ رابط المنتج للحافظة!');
          }).catch(() => {
            prompt('انسخ الرابط:', shareUrl);
          });
        } else {
          prompt('انسخ الرابط:', shareUrl);
        }
      }
    }

    const images = document.querySelectorAll('.carousel-image');
    const dots = document.querySelectorAll('.carousel-dots .dot');
    let currentIndex = 0;

    function showImage(index) {
        images.forEach(img => img.classList.remove('active'));
        dots.forEach(dot => dot.classList.remove('active'));
        images[index].classList.add('active');
        dots[index].classList.add('active');
    }

    function nextImage() {
        currentIndex = (currentIndex + 1) % images.length;
        showImage(currentIndex);
    }

    setInterval(nextImage, 4000);

    dots.forEach((dot, index) => {
        dot.addEventListener('click', () => {
            currentIndex = index;
            showImage(currentIndex);
        });
    });

    showImage(currentIndex);
  </script>
</body>
</html>
