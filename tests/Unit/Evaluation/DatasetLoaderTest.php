<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Unit\Evaluation;

use HomeSide\AiAgents\Evaluation\DatasetLoader;
use HomeSide\AiAgents\Evaluation\EvalDataset;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * DatasetLoader: JSON files and PHP array files produce EvalDataset
 * instances with preserved order.
 */
final class DatasetLoaderTest extends PHPUnitTestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir().'/ai-evals-'.uniqid();
    }

    protected function tearDown(): void
    {
        @unlink($this->tmp.'.json');
        @unlink($this->tmp.'.php');
    }

    public function test_loads_a_json_dataset(): void
    {
        file_put_contents($this->tmp.'.json', (string) json_encode([
            'key' => 'recipes-smoke',
            'cases' => [
                ['id' => 'c-1', 'input' => 'vegan cake', 'expected' => ['contains' => ['harina']]],
                ['id' => 'c-2', 'input' => 'no dairy', 'options' => ['module' => 'recipes']],
            ],
        ]));

        $dataset = DatasetLoader::load($this->tmp.'.json');

        $this->assertInstanceOf(EvalDataset::class, $dataset);
        $this->assertSame('recipes-smoke', $dataset->key);
        $this->assertCount(2, $dataset->cases);
        $this->assertSame('c-2', $dataset->cases[1]->id);
        $this->assertSame(['module' => 'recipes'], $dataset->cases[1]->options);
    }

    public function test_loads_a_php_array_dataset(): void
    {
        file_put_contents($this->tmp.'.php', <<<'PHP'
        <?php

        return [
            'key' => 'php-ds',
            'cases' => [
                ['id' => 'c-1', 'input' => 'in', 'description' => 'first'],
            ],
        ];
        PHP);

        $dataset = DatasetLoader::load($this->tmp.'.php');

        $this->assertSame('php-ds', $dataset->key);
        $this->assertSame('first', $dataset->cases[0]->description);
    }

    public function test_unknown_format_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DatasetLoader::load('/dev/null/unlikely.csv');
    }

    public function test_missing_key_is_rejected(): void
    {
        file_put_contents($this->tmp.'.json', (string) json_encode(['cases' => [['id' => 'c-1', 'input' => 'x']]]));

        $this->expectException(\InvalidArgumentException::class);

        DatasetLoader::load($this->tmp.'.json');
    }
}
