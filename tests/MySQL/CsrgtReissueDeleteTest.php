<?php

namespace App\Tests\MySQL;

use App\Tests\Functional\Utility\CsrgtReissueDeleteTest as SqliteVersion;

/**
 * The reissue cases on MySQL: deleting an original with its reissue exercises the self-referencing foreign key
 * (domestic_survey.original_survey_id) and Doctrine's delete order, which SQLite doesn't check the same way.
 */
class CsrgtReissueDeleteTest extends SqliteVersion
{
    use RunsOnMySql;
}
