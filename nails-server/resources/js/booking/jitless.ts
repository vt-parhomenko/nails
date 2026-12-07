// Zod без JIT (задача 1.3.4): CSP публічних сторінок не дозволяє eval, а zod 4 інакше пробує new Function(""), і
// браузер повідомляє про порушення CSP (securitypolicyviolation), хоч помилку й перехоплено. Імпортується першим у
// кожному вході острівця — до того, як модулі створять схеми.
import * as z from 'zod/mini';

z.config({ jitless: true });
