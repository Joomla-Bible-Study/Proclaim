Proclaim 10.7.15 is a maintenance release. AI Assist on the message edit
screen no longer gives up after 20 seconds. Generation now has two minutes,
and on servers that run PHP-FPM or LiteSpeed it runs in the background while
the screen checks back for the result. It makes no changes to the database
structure, and there is nothing to do after updating.

## AI Assist

- **Generation has two minutes, not 20 seconds.** Generating the Study Text
  could fail with "Operation timed out after 20002 milliseconds with 0 bytes
  received". Every request to the AI provider was cut off after 20 seconds,
  though the screen says the Study Text may take one to two minutes.
  Generation now has 120 seconds. Fetching the provider's model list and
  looking up a video keep the 20-second limit.
- **Generation no longer depends on one long browser request.** On servers
  that run PHP through PHP-FPM or LiteSpeed, AI Assist answers the browser at
  once and generates in the background, and the edit screen checks back every
  two seconds until the content is ready. Other servers generate while the
  request waits, as before.
- **One generation at a time.** The AI Assist button is disabled while it
  works, and a different request started meanwhile, from another tab for
  example, gets a message asking you to wait for the first to finish.
- **Clearer messages.** When the provider takes longer than two minutes, or
  the server stops the request, AI Assist says what happened and what to try,
  instead of showing the connection library's message.
