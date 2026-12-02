<?php
declare (strict_types=1);

namespace App\Tests\DataSource;

use App\DataSource\DataSourceV1;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

class DataSourceV1ExplanationTest extends TestCase
{

    public function testReturnsOnlyQuestionsWithExplanation(): void
    {
        // given
        $db = $this->createQuestionDb(true);
        $db->insert('Question', ['questionId' => '1', 'explanationHtml' => '<p>Proto 315°.</p>']);
        $db->insert('Question', ['questionId' => '2', 'explanationHtml' => null]);
        $db->insert('Question', ['questionId' => '3', 'explanationHtml' => '  ']);
        $db->insert('Question', ['questionId' => '4', 'explanationHtml' => '<p>Jiná otázka</p>']);

        // when
        $explanations = (new DataSourceV1($db))->getExplanationHtmlForQuestionIds(['1', '2', '3']);

        // then
        $this->assertSame(['1' => '<p>Proto 315°.</p>'], $explanations);
    }

    public function testDatabaseWithoutExplanationColumnHasNoExplanations(): void
    {
        // given
        $db = $this->createQuestionDb(false);
        $db->insert('Question', ['questionId' => '1']);

        // when
        $explanations = (new DataSourceV1($db))->getExplanationHtmlForQuestionIds(['1']);

        // then
        $this->assertSame([], $explanations);
    }

    public function testNoQuestionIdsMeansNoExplanations(): void
    {
        // given
        $db = $this->createQuestionDb(true);

        // when
        $explanations = (new DataSourceV1($db))->getExplanationHtmlForQuestionIds([]);

        // then
        $this->assertSame([], $explanations);
    }

    private function createQuestionDb(bool $withExplanationColumn): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $explanationColumn = $withExplanationColumn ? ', explanationHtml TEXT DEFAULT NULL' : '';
        $db->executeStatement("CREATE TABLE Question (questionId TEXT PRIMARY KEY NOT NULL{$explanationColumn})");

        return $db;
    }

}
