# Coding Standards

## Overview

PHP 8.3 code follows Magento 2 coding standards enforced by PHPCS (Magento2 ruleset), PHPMD, and PHPStan. Frontend (Hyva) follows Alpine.js and Tailwind CSS conventions. All AI-generated code must pass static analysis before being considered complete.

## Code Formatting

**Tool**: PHP_CodeSniffer with `Magento2` ruleset
**Key Settings**:
- Indentation: 4 spaces (no tabs)
- Line length: 120 characters max
- Opening braces: same line for control structures, new line for classes/methods
- PHP 8.3 strict types: `declare(strict_types=1);` required in every PHP file

**Enforcement**: Pre-commit + CI pipeline

```bash
# Check
vendor/bin/phpcs --standard=Magento2 app/code/
# Auto-fix
vendor/bin/phpcbf --standard=Magento2 app/code/
```

## Static Analysis

### PHPStan
**Level**: 6 (balanced — catches real bugs without false-positive noise)

```bash
vendor/bin/phpstan analyse app/code/ --level=6
```

**Rules**:
- No `mixed` return types without justification
- Nullable types must be explicit (`?string`, not `string|null` ambiguity)
- All public method parameters and return types must be declared
- Use `@throws` docblock for methods that can throw

### PHPMD (PHP Mess Detector)
**Rulesets**: `cleancode,codesize,controversial,design,naming,unusedcode`

```bash
vendor/bin/phpmd app/code/ text cleancode,codesize,controversial,design,naming,unusedcode
```

**Key thresholds**:
- Cyclomatic complexity: max 10 per method
- NPath complexity: max 200
- Method length: max 20 lines
- Class length: max 500 lines
- Too many public methods: max 15

## Naming Conventions

### PHP (Magento Standard)

| Element | Convention | Example |
|---------|------------|---------|
| Classes | PascalCase | `OrderProcessor`, `CustomerRepository` |
| Interfaces | PascalCase + `Interface` suffix | `OrderRepositoryInterface` |
| Abstract classes | PascalCase + `Abstract` prefix | `AbstractPaymentMethod` |
| Methods | camelCase | `getOrderById`, `processPayment` |
| Properties | camelCase | `$customerId`, `$orderItems` |
| Constants | UPPER_SNAKE_CASE | `DEFAULT_PAGE_SIZE`, `XML_PATH_ENABLED` |
| Private/protected | camelCase, no underscore prefix | `$this->helper` (not `$this->_helper`) |
| Variables | camelCase | `$orderTotal`, `$isActive` |

**File Naming**: One class per file, filename matches class name exactly.

### JavaScript / Alpine.js (Hyva)

| Element | Convention | Example |
|---------|------------|---------|
| Alpine components | camelCase function | `function cartDrawer()` |
| Alpine data props | camelCase | `isOpen`, `itemCount` |
| Event names | kebab-case | `cart-item-added`, `toggle-minicart` |
| CSS classes (Tailwind) | utility-first, no custom classes unless necessary | `flex items-center gap-4` |
| Custom Tailwind classes | BEM-like, kebab-case | `product-card__title` |
| JS files | kebab-case | `cart-drawer.js`, `product-gallery.js` |

## File Organization

**Pattern**: Magento module structure (mandatory) + Hyva theme structure

### PHP Module Structure

```text
app/code/Vendor/ModuleName/
  Block/           - View blocks (keep thin, no business logic)
  Controller/
    Adminhtml/     - Admin controllers
    Index/         - Frontend controllers
  etc/
    module.xml
    di.xml
    frontend/
      routes.xml
    adminhtml/
  Helper/          - Stateless utility helpers (avoid overuse)
  Model/           - Domain models and ResourceModels
    ResourceModel/
      Collection/
  Api/             - Service contracts (interfaces)
  Api/Data/        - Data interfaces (DTOs)
  Service/         - Business logic services (preferred over Helpers)
  Observer/        - Event observers
  Plugin/          - Interceptors
  Setup/
    Patch/Data/    - Data patches (use instead of InstallData)
    Patch/Schema/  - Schema patches
  Test/
    Unit/          - PHPUnit unit tests (mirrors source structure)
  view/
    frontend/
      templates/   - .phtml templates
      web/
        js/        - Alpine.js components
        css/       - Custom CSS (minimal, prefer Tailwind)
    adminhtml/
      templates/
```

### Hyva Theme Structure

```text
app/design/frontend/Vendor/hyva-child/
  Magento_Theme/
    layout/
    templates/
  web/
    tailwind/
      tailwind.config.js
      custom.css
    js/
      {feature}/   - Feature-based Alpine components
```

**Conventions**:
- Tests: `Test/Unit/` mirroring source structure (e.g., `Service/OrderProcessor.php` → `Test/Unit/Service/OrderProcessorTest.php`)
- No barrel/index files in PHP (not applicable)
- Templates must be logic-free — all logic in Blocks or ViewModels

## Testing Strategy

**Framework**: PHPUnit 10.x (Magento bundled)
**Coverage Target**: All public service/repository methods must have unit tests. Blocks and Controllers excluded unless they contain logic.

**Test Types**:

| Type | Tool | When to Use |
|------|------|-------------|
| Unit | PHPUnit | Services, Helpers, Models, Plugins |
| Integration | Magento Integration Tests | Database-dependent operations (when needed) |

**Conventions**:
- Test class name: `{SourceClassName}Test`
- Test method name: `test{MethodName}_{scenario}` (e.g., `testGetOrder_throwsExceptionWhenNotFound`)
- Structure: Arrange / Act / Assert with blank lines separating sections
- Mock strategy: Mock at boundaries (repositories, external services). Do not mock value objects or DTOs.
- Use `$this->createMock()` for interfaces, `$this->getMockBuilder()` when you need partial mocks

```php
public function testProcessPayment_throwsExceptionOnInvalidAmount(): void
{
    // Arrange
    $paymentService = new PaymentService($this->mockGateway);

    // Act & Assert
    $this->expectException(LocalizedException::class);
    $paymentService->process(-1.00);
}
```

## Error Handling

**Pattern**: Throw exceptions; never silently swallow errors.

**Exception Types**:

| Situation | Exception Class |
|-----------|----------------|
| User-facing validation error | `\Magento\Framework\Exception\LocalizedException` |
| Entity not found | `\Magento\Framework\Exception\NoSuchEntityException` |
| Authorization failure | `\Magento\Framework\Exception\AuthorizationException` |
| Input validation | `\Magento\Framework\Exception\InputException` |
| State/logic error | `\Magento\Framework\Exception\StateException` |
| Unexpected/system error | `\RuntimeException` or `\LogicException` |

**Rules**:
- Never catch `\Exception` unless re-throwing or at controller boundary
- Always include meaningful messages in exceptions (will be shown to users for `LocalizedException`)
- Use `__()` translation function for all user-facing exception messages
- Validate inputs at service layer entry points, not in repositories

## Logging

**Tool**: `\Psr\Log\LoggerInterface` (injected via DI, not `\Magento\Framework\App\ObjectManager`)
**Format**: Text (Magento default) — structured JSON not needed for local dev

**Levels**:

| Level | Usage |
|-------|-------|
| `error` | Exceptions caught at boundary, external API failures |
| `warning` | Recoverable issues, deprecated usage, fallback triggered |
| `info` | Significant business events (order placed, payment processed) |
| `debug` | Detailed trace for development only — must not appear in production |

**Rules**:
- Always log: caught exceptions (with full context), external API call failures, critical business events
- Never log: passwords, payment card data, customer PII (email, phone, address), session tokens
- Include context array: `$this->logger->error('Payment failed', ['order_id' => $orderId, 'exception' => $e->getMessage()])`
- No `echo`, `var_dump`, or `print_r` in any committed code
- No `\Magento\Framework\App\ObjectManager::getInstance()` — always use constructor injection

## Magento-Specific Rules

- **DI over ObjectManager**: Always inject dependencies via constructor, never use ObjectManager directly
- **Service Contracts**: Interact with modules via their `*RepositoryInterface` and `*Interface` (API layer), not Model classes directly
- **Plugins over Rewrites**: Use plugins (before/after/around) instead of class rewrites (`<preference>`) wherever possible
- **Data Patches over Setup Scripts**: Use `Patch\Data` and `Patch\Schema` — never `InstallData.php` or `UpgradeData.php`
- **ViewModels over Blocks**: For Hyva templates, prefer ViewModels (`\Magento\Framework\View\Element\Block\ArgumentInterface`) over Block classes
- **No logic in templates**: `.phtml` files contain only display logic (loops, conditionals on pre-computed values). Business logic belongs in ViewModel/Block.
