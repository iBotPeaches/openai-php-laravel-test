## OpenAI Test

* Random stuff to test OpenAI-PHP
* If you migrate - Telescope is installed to get raw HTTP requests and responses.


## Console Commands

<!-- COMMANDS:START -->

| Command | Description |
|---|---|
| `app:agent-env-session-test` | Test Agent Environments and Sessions (beta) together: template, prewarmed environment, session, files and events. |
| `app:agent-environments-test` | Test the Agent Environments API (beta): templates, environments and files. |
| `app:agent-history-stores-test` | Test Agent History Stores (beta): stores, and the sessions a store indexes through the history tool. |
| `app:agent-memory-stores-test` | Test Agent Memory Stores (beta): stores, notes and the optimistic locking of note revisions. |
| `app:agent-session-outcome-test` | Test the outcome and budget events of an Agent Session stream (beta): outcome set, evaluations and their verdict, outcome cleared, and budget consumed percentage. |
| `app:agent-session-stream-test` | Test Agent Session streaming (beta): create a session streamed, then stream the events of a follow-up turn. |
| `app:agents-test` | Test the Agents API (beta): create, list, retrieve, update and delete. |
| `app:assistant-reasoning-create` | Create and delete a reasoning assistant. |
| `app:audio-stream-transcription-test` | Test audio transcription using streamed responses. |
| `app:audio-transcribe-diarize-test` | Transcribe audio with speaker diarization. |
| `app:audio-transcribe-dynamic-response-test` | Audio transcription with different response formats. |
| `app:audio-transcription-usage-test` | Test that transcriptions and transcription streams keep usage (tokens and duration), logprobs, languages and segment_id. |
| `app:audio-translate-dynamic-response-test` | Audio translation with different response formats. |
| `app:batches-usage-test` | Test that a batch keeps its model and token usage when created, retrieved, listed and cancelled. |
| `app:chat-audio-test` | Test chat with audio response. |
| `app:chat-image-nano-banana-test` | Chat image using LiteLLM Nano model. |
| `app:chat-image-test` | Test chat with image input. |
| `app:chat-request-file-attachment-test` | Test chat with file attachment. |
| `app:chat-stored-completions-test` | Test stored chat completions: create with store, retrieve, update metadata, list with filters and pagination, then delete. |
| `app:chat-stream-audio-test` | Test streamed chat with audio output: delta.audio (id, data, transcript, expires_at) is kept on each chunk. |
| `app:chat-stream-include-usage-test` | Command description |
| `app:chatsearch-test` | Test chat with web search capabilities. |
| `app:completion-streamed-test` | Stream test with usage inclusion. |
| `app:completion-test` | Command description |
| `app:container-file-object-test` | Command description |
| `app:container-memory-network-test` | Test that the memory_limit and network_policy of a container are kept when created, retrieved and listed, and on the auto container of the code interpreter tool of a response when created, retrieved and streamed. |
| `app:container-test` | Command description |
| `app:content-provenance-checks-test` | Test the Content Provenance Checks API against a local image, local audio, a freshly generated image and an unsupported file. |
| `app:conversation-test` | Comprehensive test of conversations. |
| `app:decisions-test` | Test the Decisions API with predicate, choice and score questions over text and image input. |
| `app:events-test` | Test that the client events reach Laravel: RequestHandled for each request, and StreamOpened for a streamed one |
| `app:file-list-test` | Test listing files to confirm pagination fields are present. |
| `app:file-upload-test` | Post browser-style uploads to the /upload form and hand them to the client in every way (the upload itself, path, string, stream, PSR-7, storage, File::from), checking the file name sent and whether the API takes it. |
| `app:fine-tuning-test` | Command description |
| `app:image-edit-state-test` | Test that encrypted_edit_state and generation_id of each image, and output_tokens_details of the usage, are kept when an image is created, edited and streamed (openai-php/client#957). |
| `app:image-edit-stream-test` | Stream events for an image edit. |
| `app:image-edit-test` | Command description |
| `app:image-svg-usage-test` | Test that svg_usage is kept on the image generation response, the image edit response and the image_generation_call item of a response (openai-php/client#952). |
| `app:image-test` | Command description |
| `app:inline-moderation-test` | Test that the moderation results of the moderation option are kept on a response (created, retrieved, streamed, in the background) and on a chat (created, streamed), as a result or as an error (openai-php/client#956). |
| `app:model-test` | List available models from OpenAI |
| `app:moderation-test` | Command description |
| `app:multipart-nested-params-test` | Test nested parameters of multipart requests: keyed objects, numeric values and lists. |
| `app:realtime-client-secret-test` | Test GA realtime client secrets: create with defaults, a realtime voice session with expiry, and a transcription session. |
| `app:realtime-token-test` | Command description |
| `app:request-encoding-test` | Assert lists and booleans go over the wire like the official SDKs (key[]=, true/false) in queries and multipart bodies. |
| `app:responses-additional-tools-test` | Test that an additional_tools item is parsed when a response is created, retrieved and streamed, and in its input items and conversation items. |
| `app:responses-basic-test` | Test a basic response that uses the hosted clock tool, both plain and streamed. |
| `app:responses-cache-write-tokens-test` | Test that the cache write tokens of a response (usage.input_tokens_details) are kept when created, retrieved and streamed. |
| `app:responses-cancel-test` | Command description |
| `app:responses-code-interpreter-background-test` | Command description |
| `app:responses-code-interpreter-test` | Command description |
| `app:responses-compaction-test` | Test compaction. |
| `app:responses-computer-test` | Test the Responses API computer tool: batched actions, the preview tool, screenshot replies and round trips. |
| `app:responses-configuration-update-test` | Test that a configuration_update item (reasoning, text format, tools) is parsed in the input items of a response and in conversation items, and that the response around it still parses when created, retrieved and streamed (openai-php/client#959). |
| `app:responses-conversation-test` | Test that the conversation and the completion time of a response are kept when created, retrieved and streamed. |
| `app:responses-function-output-content-test` | Test that a function call output holding text, images and files (instead of a plain string) is parsed on response input items and conversation items, and that a plain string output still works. |
| `app:responses-function-test` | Test function calling with the responses endpoint. |
| `app:responses-image-generation-error-test` | Test that the error of a failed image generation call (moderation_blocked) is kept when created, retrieved, streamed and listed as an input item, and that a call that works has none. |
| `app:responses-image-generation-test` | Command description |
| `app:responses-image-generation-tool-settings-test` | Test that the image generation tool of a response keeps n, action, input_fidelity, complexity, frame_count, frame_duration_ms and svg when created, retrieved and streamed. |
| `app:responses-input-file-url-test` | Test listing response input items and conversation items holding a file by url, a file by id, an image by file id and an image by url. |
| `app:responses-input-tokens-test` | Test the Responses API input token count endpoint against string, message and tool input, and compare it with a real response. |
| `app:responses-mcp-connector-test` | Test for Model Context Protocol (MCP) via Connectors |
| `app:responses-mcp-require-approval-test` | Test for Model Context Protocol (MCP) |
| `app:responses-mcp-test` | Test that the status of an MCP call and the type of its error are kept when created, retrieved, streamed and listed as input or conversation items. |
| `app:responses-mcp-tool-search-test` | Test for Model Context Protocol (MCP) Tool Search |
| `app:responses-nano-model-test` | Command description |
| `app:responses-reasoning-settings-test` | Test that every reasoning setting of a response (context, mode, experimental) is kept when created, retrieved and streamed. |
| `app:responses-search-sources-test` | Test that web search sources keep their name (type "api") and file search results keep their vector_store_id, on create and stream. |
| `app:responses-service-tier-test` | Command description |
| `app:responses-shell-test` | Test the Responses API shell tool: hosted containers, local execution, attached skills and streaming. |
| `app:responses-stored-prompt-test` | Command description |
| `app:responses-stream-code-interpreter-test` | Command description |
| `app:responses-stream-mcp-item-id-test` | Test that the streamed MCP call and MCP list tools events keep their item_id and output_index, so the events of two MCP calls can be told apart (openai-php/client#955). |
| `app:responses-stream-mcp-test` | Test for Model Context Protocol (MCP) |
| `app:responses-test` | Command description |
| `app:responses-text-verbosity-test` | Test that the text verbosity of a response is read from text.verbosity when created, retrieved and streamed. |
| `app:responses-tool-async-test` | Test that the async field of function and custom tools (also inside a namespace) and of their calls is kept when a response is created, retrieved and streamed, and on input items and conversation items (openai-php/client#963). |
| `app:responses-tool-output-list-test` | Test that a custom tool call output given as a list of text, images and files is parsed on response input items and conversation items, and that input_audio parts are parsed in tool call outputs. |
| `app:responses-tool-usage-prompt-cache-test` | Test that tool_usage, prompt_cache_options, prompt_cache_retention and prompt_cache_diagnostics of a response are kept when created, retrieved and streamed. |
| `app:responses-vector-search-test` | Command description |
| `app:responses-video-read-test` | Test the video_read tool: hosted reads (create, retrieve, input items, stream) and client reads answered with ffmpeg. |
| `app:responses-web-search-action-test` | Test that web search actions (search, open_page, find_in_page) keep their queries, url and pattern on create, retrieve, stream and input item listing. |
| `app:responses-web-search-test` | Testing include of web search result sources |
| `app:responses-web-search-tool-test` | Test that the web search tool of a response keeps its filters, external_web_access and return_token_budget, and still parses without a search_context_size. |
| `app:skills-test` | Comprehensive test of skills and skill versions. |
| `app:uploads-test` | Test the Uploads API: create, send a file in parts, complete, then cancel a second upload. |
| `app:usage-test` | Test the organization usage and costs endpoints (admin key): costs, pagination, grouping, and all 11 usage endpoints against the raw API response. |
| `app:vaults-test` | Test the Vaults API (beta): vaults and credentials of every auth type. |
| `app:vector-store-create-delete-test` | Creates a vector store with no description and then deletes it |
| `app:webhooks-test` | Test the Webhook Endpoints API: event types, create, list, retrieve, update, rotate secret, test and delete. |

<!-- COMMANDS:END -->
