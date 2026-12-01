<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Tests\Unit\Backend;

use PHPUnit\Framework\Attributes\Test;
use RDLAB\ServerAnalytics\Backend\CsvWriter;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class CsvWriterTest extends UnitTestCase
{
    #[Test]
    public function writesHeaderAndRowsAndNeutralisesFormulas(): void
    {
        $csv = (new CsvWriter())->toString(
            ['path', 'views', 'share'],
            [['/a,b', 3, 12.5], ['=HYPERLINK("x")', 1, 0.0], ['@SUM(A1)', 2, 1]]
        );
        self::assertSame(
            "path,views,share\n\"/a,b\",3,12.5\n\"'=HYPERLINK(\"\"x\"\")\",1,0\n'@SUM(A1),2,1\n",
            $csv
        );
    }
}
