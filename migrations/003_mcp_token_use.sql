-- 003_mcp_token_use: single-use marker for MCP apply tokens (MCP-03). A token is
-- consumed by an atomic claim on this column so it cannot be replayed.

ALTER TABLE import_previews ADD COLUMN IF NOT EXISTS mcp_token_used_at timestamptz NULL;
