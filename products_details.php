<?php
// تمت إزالة فحص الجلسة لتمكين العرض العام
session_start();

// Security headers
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer-when-downgrade');

// DB connection (يفترض أن هذا الملف موجود في المسار الصحيح)
require_once __DIR__ . '/db_config/db.php';

$product = null;
$variants = [];
$images = [];
$suggestedProducts = [];
$recentlyViewedProducts = [];
$error = '';
$userId = 0; 

// ***************************************************************
// دوال المساعدة
// ***************************************************************

function safeGet($array, $key, $default = '') {
    return isset($array[$key]) && $array[$key] !== null ? $array[$key] : $default;
}

function safeNumber($value, $decimals = 2) {
    if ($value === null || $value === '') return '0.00';
    return number_format((float)$value, $decimals, '.', '');
}

// دالة لجلب البيانات الرئيسية للمنتج وصوره ومتغيراته
function fetchProductData($conn, $productId) {
    global $error;
    $variants = [];
    $images = [];

    try {
        // 1. جلب بيانات المنتج الأساسية
        $stmt = $conn->prepare('
            SELECT p.*, c.name as category_name 
            FROM products p 
            LEFT JOIN categories c ON p.category_id = c.id 
            WHERE p.product_id = ? LIMIT 1
        ');
        $stmt->execute([$productId]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            $error = "عذراً، لم يتم العثور على هذا المنتج.";
            return null;
        }

        // 2. جلب متغيرات المنتج (المقاسات والكميات)
        $variantStmt = $conn->prepare('
            SELECT variant_id, size, quantity, sku 
            FROM product_variants 
            WHERE product_id = ? 
            ORDER BY FIELD(size, "S", "M", "L", "XL", "XXL", "XXXL"), size ASC
        ');
        $variantStmt->execute([$productId]);
        $variants = $variantStmt->fetchAll(PDO::FETCH_ASSOC);

        // 3. جلب الصور الفرعية
        $imageStmt = $conn->prepare('
            SELECT image_url 
            FROM product_sub_images 
            WHERE product_id = ? 
            ORDER BY sort_order ASC
        ');
        $imageStmt->execute([$productId]);
        $images = $imageStmt->fetchAll(PDO::FETCH_COLUMN);

    } catch (PDOException $e) {
        $error = "حدث خطأ أثناء جلب بيانات المنتج: " . $e->getMessage();
        return null;
    }
    
    $product['variants'] = $variants;
    $product['images'] = $images;
    return $product;
}

// دالة لجلب المنتجات المقترحة (8 منتجات عشوائية)
function fetchSuggestedProducts($conn, $currentProductId) {
    try {
        $sql = "
            SELECT p.product_id AS id, p.name, p.base_price AS price,
            (SELECT psi.image_url FROM product_sub_images psi 
             WHERE psi.product_id = p.product_id 
             ORDER BY psi.sort_order ASC LIMIT 1) AS image_url
            FROM products p
            WHERE p.product_id != ? 
            ORDER BY RAND() 
            LIMIT 8
        ";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$currentProductId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

// دالة لعرض بطاقة المنتج الأفقية (لأقسام المقترحات والمشاهدات)
function renderProductCardHorizontal($product) {
    $productId = safeGet($product, 'id');
    $productName = safeGet($product, 'name', 'منتج بلا اسم');
    $price = safeGet($product, 'price');
    $imageUrl = safeGet($product, 'image_url', '/placeholder.png');
    
    ?>
    <div class="product-card bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden flex flex-col flex-shrink-0 w-44">
        <a href="product_details.php?id=<?php echo $productId; ?>" class="w-full relative p-2">
            <div class="w-full aspect-square bg-gray-100 rounded-lg relative overflow-hidden">
                <img 
                    src="<?php echo htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8'); ?>" 
                    alt="<?php echo htmlspecialchars($productName, ENT_QUOTES, 'UTF-8'); ?>"
                    class="w-full h-full object-cover"
                    onerror="this.src='/placeholder.png'"
                >
            </div>
        </a>
        <div class="px-2 py-1 flex flex-col flex-1">
            <h3 class="font-normal text-gray-900 text-sm line-clamp-2 leading-tight">
                <?php echo htmlspecialchars($productName, ENT_QUOTES, 'UTF-8'); ?>
            </h3>
            <div class="mt-1 flex items-center justify-start">
                <span class="text-lg font-bold text-orange-main">
                    <?php echo safeNumber($price, 0); ?> دج
                </span>
            </div>
            <div class="mt-2 pb-2">
                <a href="product_details.php?id=<?php echo $productId; ?>" class="w-full py-1 px-2 rounded-lg text-xs transition-colors text-white text-center bg-orange-main hover:bg-orange-dark">
                    <i class="fa-solid fa-eye mr-1"></i> عرض التفاصيل
                </a>
            </div>
        </div>
    </div>
    <?php
}


// جلب بيانات المنتج إذا تم توفير ID
if (isset($_GET['id']) && is_numeric($_GET['id'])) {
    $productId = (int)$_GET['id'];
    $product = fetchProductData($conn, $productId);
    
    if ($product) {
        $variants = $product['variants'];
        $images = $product['images'];
        $suggestedProducts = fetchSuggestedProducts($conn, $productId);
    }
} else {
    $error = "لم يتم تحديد معرف المنتج.";
}
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?php echo $product ? htmlspecialchars(safeGet($product, 'name', 'تفاصيل المنتج'), ENT_QUOTES, 'UTF-8') : 'تفاصيل المنتج'; ?> - السوق الجزائري</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@300;400;600;700&display=swap" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
  <style>
    /* ************************************************************* */
    /* تنسيق خاص بـ Orange Theme */
    /* ************************************************************* */
    :root {
      --color-primary: #f97316; /* Orange 600 */
      --color-primary-dark: #ea580c; /* Orange 700 */
      --color-primary-light: #ffedd5; /* Orange 100 */
    }
    body { font-family: 'Cairo', sans-serif; background-color: #f7f7f7; }
    .bg-orange-main { background-color: var(--color-primary); }
    .text-orange-main { color: var(--color-primary); }
    .border-orange-main { border-color: var(--color-primary); }
    .hover\:bg-orange-dark:hover { background-color: var(--color-primary-dark); }
    
    .horizontal-scroll-container {
        display: flex;
        overflow-x: auto;
        gap: 12px;
        padding-bottom: 8px; 
        -ms-overflow-style: none;
        scrollbar-width: none;
    }
    .horizontal-scroll-container::-webkit-scrollbar {
        display: none;
    }
    .main-image-container {
        position: relative;
        overflow: hidden;
        width: 100%;
        padding-top: 100%; 
        background-color: #f3f4f6;
    }
    .main-image {
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        object-fit: cover;
        transition: opacity 0.3s ease;
    }
    .thumb-image {
        flex-shrink: 0; 
        width: 70px;
        height: 70px;
        object-fit: cover;
        cursor: pointer;
        border: 2px solid transparent;
        transition: border-color 0.2s;
    }
    .thumb-image.active {
        border-color: var(--color-primary);
    }
    /* ************************************************************* */
    /* نمط شرائح المقاسات الجديدة (Chips) */
    /* ************************************************************* */
    .size-chip {
        display: flex;
        align-items: center;
        justify-content: center;
        min-width: 50px;
        height: 40px;
        padding: 0 10px;
        border-radius: 8px;
        border: 2px solid #d1d5db; /* اللون الافتراضي للحدود */
        font-weight: 700;
        cursor: pointer;
        transition: all 0.15s ease-in-out;
        background-color: white; /* اللون الافتراضي للخلفية */
        color: #1f2937; /* اللون الافتراضي للنص */
        position: relative; 
        z-index: 10;
        pointer-events: auto !important;
    }
    .size-chip:hover:not([disabled]) {
        box-shadow: 0 0 0 2px var(--color-primary-light);
    }
    .size-chip[disabled] {
        opacity: 0.5;
        cursor: not-allowed;
        background-color: #f3f4f6 !important; 
        color: #9ca3af !important;
        text-decoration: line-through;
        border-color: #e5e7eb !important;
        box-shadow: none;
    }
    .size-chip-selected {
        /* هذا الكلاس سيُضاف/يُزال بواسطة JS */
        box-shadow: 0 4px 8px -2px rgba(249, 115, 22, 0.3); 
    }
  </style>
</head>
<body class="bg-gray-50">
  <div class="flex flex-col min-h-screen bg-gray-50">
    <header class="bg-orange-600 sticky top-0 z-30 shadow-md">
        <div class="max-w-7xl mx-auto px-4 py-3 flex items-center justify-between">
            <div class="flex items-center">
                <img src="https://ara-stores.com/uploads/images/logo.png" alt="Logo" class="h-10 w-auto">
            </div>
            
            <div class="flex items-center flex-1 mx-4 max-w-lg">
                <form method="GET" action="index.php" class="search-container flex items-center w-full">
                    <div class="relative w-full">
                        <input type="text" placeholder="البحث في المنتجات..."
                               class="w-full pl-12 pr-4 py-2 border-2 border-white rounded-full focus:ring-2 focus:ring-orange-800 focus:border-orange-800 transition-colors text-gray-800">
                        <i class="fa-solid fa-search absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400"></i>
                    </div>
                </form>
            </div>
            
            <a href="/cart" class="text-white hover:text-orange-200 transition-colors relative">
                <i class="fa-solid fa-shopping-cart text-2xl"></i>
                <span class="absolute top-0 right-0 -mt-2 -mr-2 bg-red-600 text-white text-xs rounded-full h-5 w-5 flex items-center justify-center border-2 border-orange-600" style="font-size: 10px;">0</span>
            </a>
        </div>
    </header>

    <main class="flex-1 overflow-x-hidden">
        <div class="max-w-7xl mx-auto px-4 py-6 space-y-6">
            
            <button onclick="history.back()" class="flex items-center text-gray-700 hover:text-orange-main">
                <i class="fa-solid fa-arrow-right text-lg ml-2"></i>
                <span>الرجوع إلى المنتجات</span>
            </button>
            
            <?php if ($error): ?>
                <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative" role="alert">
                    <span class="block sm:inline"><?php echo $error; ?></span>
                </div>
            <?php else: ?>
                <div class="bg-white rounded-xl shadow-lg border border-gray-100 p-4 md:p-6 space-y-6">
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        
                        <div class="flex flex-col space-y-4">
                            <div class="main-image-container rounded-xl shadow-md">
                                <img id="mainProductImage" 
                                     src="<?php echo htmlspecialchars($images[0] ?? '/placeholder.png'); ?>" 
                                     alt="صورة المنتج الرئيسية" 
                                     class="main-image">
                            </div>
                            
                            <?php if (!empty($images)): ?>
                            <div class="flex space-x-3 space-x-reverse overflow-x-auto pb-2">
                                <?php foreach ($images as $index => $image): ?>
                                    <img src="<?php echo htmlspecialchars($image); ?>" 
                                         alt="صورة مصغرة <?php echo $index + 1; ?>"
                                         class="thumb-image rounded-lg <?php echo $index === 0 ? 'active' : ''; ?>"
                                         onclick="document.getElementById('mainProductImage').src='<?php echo htmlspecialchars($image); ?>'; document.querySelectorAll('.thumb-image').forEach(img => img.classList.remove('active')); this.classList.add('active');"
                                    >
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                        
                        <div class="flex flex-col space-y-6">
                            
                            <div class="border-b border-gray-200 pb-4">
                                <h1 class="text-2xl font-bold text-gray-900 mb-2">
                                    <?php echo htmlspecialchars(safeGet($product, 'name')); ?>
                                </h1>
                                <p class="text-sm text-gray-600">التصنيف: 
                                    <span class="font-semibold text-orange-main"><?php echo htmlspecialchars(safeGet($product, 'category_name', 'غير محدد')); ?></span>
                                </p>
                                <div class="mt-4">
                                    <span class="text-4xl font-extrabold text-orange-main">
                                        <?php echo safeNumber(safeGet($product, 'base_price', 0), 0); ?>
                                    </span>
                                    <span class="text-xl font-bold text-gray-600"> دج</span>
                                </div>
                            </div>
                            
                            <?php if (!empty($variants)): ?>
                            <div class="space-y-3">
                                <h3 class="text-base font-bold text-gray-800">اختيار المقاس:</h3>
                                <div class="flex flex-wrap gap-3">
                                    <?php foreach ($variants as $variant): ?>
                                        <button 
                                            class="size-chip"
                                            data-variant-id="<?php echo $variant['variant_id']; ?>"
                                            data-quantity="<?php echo $variant['quantity']; ?>"
                                            onclick="selectVariant(this)"
                                            <?php echo $variant['quantity'] <= 0 ? 'disabled' : ''; ?>
                                        >
                                            <?php echo htmlspecialchars($variant['size']); ?> 
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                                <p id="variant-status" class="text-sm font-bold text-red-500 hidden pt-2">الرجاء اختيار مقاس المنتج أولاً.</p>
                            </div>
                            <?php endif; ?>
                            
                            <div class="flex gap-3 pt-4">
                                <button id="buyNowBtn" 
                                        class="flex-1 px-4 py-3 text-base font-bold rounded-lg text-white bg-green-600 hover:bg-green-700 transition-colors"
                                        onclick="handleBuyNow(<?php echo $product['product_id']; ?>)">
                                    <i class="fa-solid fa-bolt mr-1"></i> إشتري الآن
                                </button>
                                <button id="addToCartBtn" 
                                        class="flex-1 px-4 py-3 text-base font-bold rounded-lg text-orange-main border border-orange-main hover:bg-orange-light transition-colors"
                                        onclick="handleAddToCart(<?php echo $product['product_id']; ?>)">
                                    <i class="fa-solid fa-cart-plus mr-1"></i> أضف للسلة
                                </button>
                            </div>
                            
                        </div>
                    </div>
                    
                    <div class="bg-gray-50 rounded-lg p-5 mt-6">
                        <h3 class="text-xl font-bold text-gray-900 mb-3 border-b pb-2">وصف المنتج</h3>
                        <p class="text-gray-700 whitespace-pre-wrap">
                            <?php echo nl2br(htmlspecialchars(safeGet($product, 'description', 'لا يوجد وصف مفصل متاح لهذا المنتج.')), ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                    </div>

                </div>
                
                <section class="mt-8">
                    <h2 class="text-xl font-bold text-gray-900 mb-4">آخر المنتوجات التي شاهدتها</h2>
                    <?php if (!empty($recentlyViewedProducts)): ?>
                        <div class="horizontal-scroll-container">
                            <?php foreach ($recentlyViewedProducts as $product): ?>
                                <?php renderProductCardHorizontal($product); ?>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-4 text-gray-500 bg-white rounded-lg shadow-sm">لا توجد منتجات تم عرضها مؤخراً.</div>
                    <?php endif; ?>
                </section>
                
                <section class="mt-8">
                    <h2 class="text-xl font-bold text-gray-900 mb-4">مقترحات لك</h2>
                    <?php if (!empty($suggestedProducts)): ?>
                        <div class="horizontal-scroll-container">
                            <?php foreach ($suggestedProducts as $product): ?>
                                <?php renderProductCardHorizontal($product); ?>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-4 text-gray-500 bg-white rounded-lg shadow-sm">لا توجد مقترحات متاحة حالياً.</div>
                    <?php endif; ?>
                </section>

            <?php endif; ?>
        </div>
    </main>
    
    <?php 
    if (file_exists('footer.php')) {
        // إذا كان لديك ملف footer.php قم بتضمينه
        // include 'footer.php'; 
    }
    ?>
    
  </div>
    
  <script>
    // متغير عالمي لتخزين المقاس المختار
    let selectedVariantId = null;
    const ORANGE_MAIN = '#f97316'; // Orange 600
    const WHITE_DEFAULT = 'white';
    const GRAY_BORDER = '#d1d5db'; // gray-300
    const GRAY_TEXT = '#1f2937'; // gray-800
    
    // ***************************************************************
    // الدوال تم تعريفها في النطاق العام
    // ***************************************************************
    
    /**
     * وظيفة لاختيار المقاس وتحديث الحالة. (تضمن تلوين الخلفية بالـ !important)
     */
    function selectVariant(button) {
        // 1. إزالة التنسيق البرتقالي من كل المقاسات وإعادة اللون الافتراضي
        document.querySelectorAll('.size-chip').forEach(btn => {
            btn.classList.remove('size-chip-selected'); 
            // إعادة تعيين النمط الأبيض الافتراضي
            btn.style.setProperty('background-color', WHITE_DEFAULT, 'important');
            btn.style.setProperty('color', GRAY_TEXT, 'important');
            btn.style.setProperty('border-color', GRAY_BORDER, 'important');
        });

        if (button.hasAttribute('disabled')) {
            return;
        }

        // 2. تطبيق التنسيق البرتقالي على الزر المختار
        button.classList.add('size-chip-selected');
        
        // **التطبيق المباشر بـ !important:** فرض اللون البرتقالي للخلفية
        button.style.setProperty('background-color', ORANGE_MAIN, 'important');
        button.style.setProperty('color', WHITE_DEFAULT, 'important');
        button.style.setProperty('border-color', ORANGE_MAIN, 'important');


        // 3. تخزين المقاس المختار وإخفاء رسالة التنبيه
        const variantStatus = document.getElementById('variant-status');
        selectedVariantId = button.dataset.variantId;
        
        if(variantStatus) variantStatus.classList.add('hidden');
    }


    /**
     * دوال الشراء والإضافة للسلة - التحقق من الاختيار
     */
    function handleBuyNow(productId) {
        const variantStatus = document.getElementById('variant-status');
        const hasVariants = document.querySelectorAll('.size-chip').length > 0;
        
        // إذا كان يتطلب اختيار مقاس ولم يتم الاختيار
        if (!selectedVariantId && hasVariants) {
            if(variantStatus) {
                variantStatus.textContent = 'الرجاء اختيار مقاس المنتج أولاً لإتمام الشراء.';
                variantStatus.classList.remove('hidden');
            }
            return;
        }
        
        const quantity = 1; 
        
        alert(`شراء فوري للمنتج ID: ${productId}، المقاس ID: ${selectedVariantId || 'N/A'}، الكمية: ${quantity}.`);
    }

    function handleAddToCart(productId) {
        const variantStatus = document.getElementById('variant-status');
        const hasVariants = document.querySelectorAll('.size-chip').length > 0;

        if (!selectedVariantId && hasVariants) {
            if(variantStatus) {
                variantStatus.textContent = 'الرجاء اختيار مقاس المنتج أولاً لإضافته للسلة.';
                variantStatus.classList.remove('hidden');
            }
            return;
        }
        
        const quantity = 1;

        alert(`تم إضافة المنتج ID: ${productId}، المقاس ID: ${selectedVariantId || 'N/A'}، الكمية: ${quantity} إلى السلة بنجاح!`);
    }

    // ***************************************************************
    // تهيئة الصفحة عند التحميل (DOMContentLoaded)
    // ***************************************************************

    document.addEventListener('DOMContentLoaded', function() {
        
        const allVariantButtons = document.querySelectorAll('.size-chip');
        const firstAvailableVariant = document.querySelector('.size-chip:not([disabled])');
        const variantStatus = document.getElementById('variant-status');
        
        
        if (firstAvailableVariant) {
            // تفعيل أول مقاس متوفر عند التحميل (لتلوين المقاس فقط)
            selectVariant(firstAvailableVariant); 
        } else if (allVariantButtons.length > 0) {
            // حالة: وجود مقاسات ولكن كلها غير متوفرة (quantity=0)
             if (variantStatus) {
                variantStatus.textContent = 'عذراً، هذا المنتج غير متوفر حالياً بكل المقاسات. يرجى الانتظار لحين توفره.';
                variantStatus.classList.remove('hidden');
            }
        } else {
             // حالة: عدم وجود مقاسات بالأساس
            selectedVariantId = 'N/A';
        }
    });

</script>
</body>
</html>
