<?php

namespace Tests\Unit\Mcp\Tools;

use App\Mcp\Tools\ClaimWorkflowTaskTool;
use App\Mcp\Tools\CreateLedgerTool;
use App\Mcp\Tools\ExecuteApprovalTool;
use App\Mcp\Tools\GetActivityLogTool;
use App\Mcp\Tools\GetClientBootstrapManifestTool;
use App\Mcp\Tools\GetFoldersTool;
use App\Mcp\Tools\GetLedgerDefinesTool;
use App\Mcp\Tools\GetLedgerDetailTool;
use App\Mcp\Tools\GetOutsideSpaceHitsTool;
use App\Mcp\Tools\GetPendingApprovalsTool;
use App\Mcp\Tools\GetRelatedLedgersTool;
use App\Mcp\Tools\GetSearchTermsTool;
use App\Mcp\Tools\GetTagsTool;
use App\Mcp\Tools\GetWorkflowHistoryTool;
use App\Mcp\Tools\ReadMcpResourceTool;
use App\Mcp\Tools\SearchLedgersTool;
use App\Mcp\Tools\SuggestQueriesTool;
use App\Mcp\Tools\UpdateLedgerTool;
use Laravel\Mcp\Server\Tool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class McpSchemaDescriptionTest extends TestCase
{
    /**
     * @return array<string, array{0: class-string<Tool>}>
     */
    public static function toolClassProvider(): array
    {
        return [
            'claim' => [ClaimWorkflowTaskTool::class],
            'create' => [CreateLedgerTool::class],
            'execute' => [ExecuteApprovalTool::class],
            'activity-log' => [GetActivityLogTool::class],
            'bootstrap' => [GetClientBootstrapManifestTool::class],
            'folders' => [GetFoldersTool::class],
            'defines' => [GetLedgerDefinesTool::class],
            'detail' => [GetLedgerDetailTool::class],
            'outside-hits' => [GetOutsideSpaceHitsTool::class],
            'pending' => [GetPendingApprovalsTool::class],
            'related' => [GetRelatedLedgersTool::class],
            'terms' => [GetSearchTermsTool::class],
            'tags' => [GetTagsTool::class],
            'history' => [GetWorkflowHistoryTool::class],
            'resource' => [ReadMcpResourceTool::class],
            'search' => [SearchLedgersTool::class],
            'suggest' => [SuggestQueriesTool::class],
            'update' => [UpdateLedgerTool::class],
        ];
    }

    /**
     * @param  class-string<Tool>  $class
     */
    #[Test]
    #[DataProvider('toolClassProvider')]
    public function every_parameter_exposes_a_description(string $class): void
    {
        $tool = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        $properties = $tool->toArray()['inputSchema']['properties'] ?? [];

        $this->assertNotEmpty($properties, $class.' has no input properties');

        foreach ($properties as $name => $schema) {
            $this->assertArrayHasKey('description', $schema, $class.'::'.$name.' must carry a description');
            $this->assertNotEmpty($schema['description'], $class.'::'.$name.' description must not be empty');
        }
    }

    #[Test]
    public function concatenated_descriptions_survive_the_rewrite(): void
    {
        $tool = (new \ReflectionClass(UpdateLedgerTool::class))->newInstanceWithoutConstructor();

        $properties = $tool->toArray()['inputSchema']['properties'];

        $this->assertSame(
            'Optional tag update operation. Accepted for forward-compatible requests, but the initial MCP update contract rejects tag updates.',
            $properties['tag_operation']['description']
        );
        $this->assertSame(
            'Optional tag names for tag updates. Accepted for forward-compatible requests, but the initial MCP update contract rejects tag updates.',
            $properties['tag_values']['description']
        );
    }

    #[Test]
    public function search_q_keeps_its_intended_text(): void
    {
        $tool = (new \ReflectionClass(SearchLedgersTool::class))->newInstanceWithoutConstructor();

        $properties = $tool->toArray()['inputSchema']['properties'];

        $this->assertStringContainsString('Full-text search keyword', $properties['q']['description']);
        $this->assertStringContainsString('Space-separated for AND', $properties['q']['description']);
    }

    #[Test]
    public function update_exposes_the_optional_expected_latest_diff_id(): void
    {
        $tool = (new \ReflectionClass(UpdateLedgerTool::class))->newInstanceWithoutConstructor();

        $properties = $tool->toArray()['inputSchema']['properties'];

        $this->assertArrayHasKey('expected_latest_diff_id', $properties);
        $this->assertSame('integer', $properties['expected_latest_diff_id']['type']);
        $this->assertSame(0, $properties['expected_latest_diff_id']['minimum']);
        $this->assertArrayNotHasKey('required', $properties['expected_latest_diff_id']);

        $description = $properties['expected_latest_diff_id']['description'];
        $this->assertStringContainsString('latest_diff_id', $description);
        $this->assertStringContainsString('nothing is written', $description);
        $this->assertStringContainsString('Omit it to keep the previous last-write-wins behavior', $description);
    }

    #[Test]
    public function search_format_description_names_latest_diff_id_as_the_update_version(): void
    {
        $tool = (new \ReflectionClass(SearchLedgersTool::class))->newInstanceWithoutConstructor();

        $properties = $tool->toArray()['inputSchema']['properties'];

        $description = $properties['format']['description'];
        $this->assertStringContainsString('latest_diff_id', $description);
        $this->assertStringContainsString('expected_latest_diff_id', $description);
        $this->assertStringContainsString('workflow transitions do not advance it', $description);
    }
}
