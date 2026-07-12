<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Logger;

use Magento\Framework\Filesystem\DriverInterface;
use Magento\Framework\Logger\Handler\Base;
use Monolog\Logger;

/**
 * Writes the audit trail to its own file, in its own format.
 *
 * The channel is separate by construction, not by convention: operations reads errors, compliance
 * reads history, and nothing else writes to this handler's file.
 *
 * This class exists because di.xml alone cannot express it. Magento\Framework\Logger\Handler\Base
 * hardcodes setFormatter(new LineFormatter(...)) at the end of its constructor
 * (framework/Logger/Handler/Base.php:60), and DI can pass constructor arguments but cannot call a
 * setter afterwards — so a plain virtualType of Base would always emit
 * "[timestamp] channel.INFO: message [] []" instead of a JSON line. Overriding the formatter after
 * calling the parent constructor is the only place the override can happen.
 */
class AuditHandler extends Base
{
    /**
     * Audit file, relative to the Magento base directory.
     *
     * @var string
     */
    protected $fileName = '/var/log/sales_proposal_audit.log';

    /**
     * Audit records are informational: every action is recorded, none of them is an error.
     *
     * @var int
     */
    protected $loggerType = Logger::INFO;

    /**
     * @param DriverInterface $filesystem
     * @param AuditFormatter $formatter
     * @param string|null $filePath
     * @param string|null $fileName
     */
    public function __construct(
        DriverInterface $filesystem,
        AuditFormatter $formatter,
        ?string $filePath = null,
        ?string $fileName = null
    ) {
        parent::__construct($filesystem, $filePath, $fileName);

        $this->setFormatter($formatter);
    }
}
