---
"evervault-php": minor
---

Breaking: encrypt with P-384 by default. Before, the SDK always encrypted with P-256. Set the curve with the new `curve` option: `new Evervault($appId, $apiKey, ['curve' => 'P-256'])`. Values encrypted with P-384 have a different version segment, and their ephemeral key is 22 characters longer (66 base64 characters, not 44). To keep the earlier output, set `'curve' => 'P-256'`. Values that you encrypted before still decrypt. The constructor now throws `EvervaultError` for an unsupported curve, and `encrypt()` throws it when the app's keys do not include a key for the curve.
