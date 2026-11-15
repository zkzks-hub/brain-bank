---
title: Providers and models
summary: Add a provider with its key, test the connection, add models with prices and effort values, and switch them off.
audience: [super-admin]
section: ai
order: 10
screens: [platform.ai, platform.ai.create, platform.ai.store, platform.ai.show, platform.ai.edit, platform.ai.update, platform.ai.test, platform.ai.models.create, platform.ai.models.store, platform.ai.models.edit, platform.ai.models.update]
---

# Providers and models

Open **AI**, tab **Providers**. The list shows each provider, how many models
are in use, whether it may receive internal knowledge, its last connection test
and whether it is in use.

## Add a provider

1. Press **Add provider**.
2. Under **Start from**, choose **OpenAI**, **DeepSeek**, **Anthropic
   (Claude)** or **Other OpenAI-compatible**. The form fills in the usual values for that
   provider. Every value stays editable.
3. Check the fields:

   | Field | Notes |
   |---|---|
   | Name | Shown on the routing and usage screens. |
   | Type | **OpenAI-compatible** (OpenAI, DeepSeek and other services with the same request format) or **Anthropic**. |
   | Address | The API address from the provider's documentation, starting with https://. |
   | API key | From the provider's own dashboard. Stored encrypted and never shown again. |
   | Output limit field | OpenAI-compatible only. OpenAI: max_completion_tokens. DeepSeek: max_tokens. |
   | Effort field | OpenAI-compatible only. reasoning_effort, or None if the service has no effort setting. |
   | JSON mode | OpenAI-compatible only. JSON schema, JSON object or None. Brain Bank checks every answer either way. |
   | Time limit (seconds) | How long to wait for one answer, 5 to 300. Default 60. |
   | May receive internal knowledge | Leave **off** until the client's policy is signed. See [Internal knowledge consent](ai-internal-knowledge.md). |

4. Press **Add provider**.
5. On the provider's page, press **Test connection**.

## Test connection

The test asks the provider which models your key can use. It spends no tokens.
The result shows on the page and in the list:

- **Connected (time)**: "Connected. N models available to this key", and
  whether every model you use was found ("Not found: ..." lists the missing ones).
- **Failed (time)**: the reason, for example a wrong key or address.

Test again after changing the key or the address.

## The API key

After saving, only the last four characters are shown ("Saved, ends in
abcd"). To replace the key, edit the provider and paste the new one. Leave the
field empty to keep the saved key. Changing the key is recorded in the log as
"(changed)", never the key itself.

A saved key is only ever sent to the host it was saved for. If you change the
**Address** to another host, Brain Bank asks for the key again. Private or
local addresses (for example 10.x, 192.168.x or localhost) are refused, and a
provider that answers with a redirect fails the test with "answered with a
redirect": check the address in the provider's documentation.

## Add a model

1. On the provider's page, press **Add model**.
2. Fill in:

   | Field | Notes |
   |---|---|
   | Model id | Exactly as the provider writes it. Test connection lists the ids your key can use. |
   | Label | The name shown in Brain Bank. |
   | Output limit (tokens) | The most a task may ask this model to write in one answer. |
   | Input, Output | US dollars per **million** tokens, from the provider's price page. |
   | Cached input | When the provider prices repeated input lower. Empty means the input price. |
   | Effort: Light, Standard, Deep, Maximum | The provider's own effort value for each step, sent as it is (for example low, medium, high). Empty sends none. |

3. Press **Add model**.

Prices change. Check them now and then: the cost of every call is worked out
from the prices saved at the time of the call.

## Switch off a provider or model

Providers and models are never deleted, so their history stays.

- Edit the provider and untick **In use**: every call to it stops. Its models
  and history are kept.
- Edit a model and untick **In use**: it leaves routing. Its history is kept.

Requests for a task whose main model is off go to its fallback.
