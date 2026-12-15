<?php
interface McpProvider
{
    /**
     * Возвращает описание всех tools провайдера.
     *
     * @return array<int, array{
     *     name: string,
     *     description: string,
     *     inputSchema: array{
     *         type: string,
     *         properties: array<string, array>,
     *         required?: array<int, string>
     *     },
     *     outputSchema?: array
     * }>
     */
    public function getMcpTools(): array;

    public function callMcpTool(string $name, array $arguments = []);
}
