module.exports = {
  apps: [
    {
      name: 'agent-mcp',
      cwd: '/var/www/sendra/wallet/agent-mcp',
      script: 'src/http.js',
      interpreter: 'node',
      env: {
        AGENT_MCP_PORT: '3004',
        SENDRA_AGENT_API_BASE: 'https://api.usesendra.com/v1',
      },
    },
  ],
};
