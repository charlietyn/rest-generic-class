# Upgrading to rest-generic-class 3.2.1 / Actualizar a rest-generic-class 3.2.1

## English

A security patch. An existing `config/rest-generic-class.php` keeps working; publish nothing.

### Responses that change

| Request | 3.2.0 | 3.2.1 | Switch |
| --- | --- | --- | --- |
| `relations` with a segment that is not a relation, at any level | 500, or worse | 400 `Relation 'x' is not allowed.` | — |
| nested `relations` through a model with `const RELATIONS` that leaves the next one out | loaded | 400 | declare it in `RELATIONS` |
| nested `relations` through a model without `RELATIONS` (Spatie's `Role`, ...) | loaded | loaded when the method has a relation as its return type; 400 otherwise | declare the type or `RELATIONS` |
| nested `relations` below a `morphTo` | loaded | 400 | — |
| more than 5 levels in `relations` | loaded | 400 | `filtering.max_relation_depth` |
| `relations` as an object (`{"name": ...}`) on relation endpoints | accepted | 400 | — |
| a JSON path whose keys are not `[A-Za-z0-9_-]` in `oper`, `attr`/`eq`, `orderby` | accepted | 400 | — |
| relation create/update/delete, `attach`, `detach`, `sync`, `toggle`, `updatePivot` | 500 | they work | — |
| `_relation`, `_scenario` sent by the client to a route that injects them | the client won | the route wins | — |
| `_scenario` that does not belong to the action (`none`, `sync` on `store`, ...) | its rules, often none | 400 | `validation.client_scenarios` |
| `_scenario` that the rules do not define | 500 | 400 | — |
| `_specific` outside the validate endpoint | only the keys sent were validated | ignored | `validation.allow_specific` |
| PDF `template` other than `pdf` | rendered | 400 | `export.templates` |
| export `filename` | as sent; 500 with `/` or without extension | cleaned, with a spreadsheet or `pdf` extension | — |

### What to check

1. **The relation write routes.** They answered 500 and now write: review their permissions and rules.
2. Models that `relations` goes through: every nested relation in use must be in `RELATIONS`.
3. Clients that send their own `_scenario` to a write endpoint: inject it in the route
   (`inject:_scenario=...`) or list it in `validation.client_scenarios`. This includes a scenario that a
   middleware of the project merges into the request. The validate endpoint accepts any.
4. PDF views other than `pdf`, also when the project calls `exportPdf()` itself: list them.

## Español

Un parche de seguridad. Un `config/rest-generic-class.php` ya publicado sigue sirviendo; no hay que publicar nada.

### Respuestas que cambian

| Petición | 3.2.0 | 3.2.1 | Interruptor |
| --- | --- | --- | --- |
| `relations` con un tramo que no es una relación, en cualquier nivel | 500, o algo peor | 400 `Relation 'x' is not allowed.` | — |
| `relations` anidadas a través de un modelo cuyo `const RELATIONS` no incluye la siguiente | se cargaba | 400 | declararla en `RELATIONS` |
| `relations` anidadas a través de un modelo sin `RELATIONS` (`Role` de Spatie…) | se cargaba | se carga si el método declara una relación como tipo de retorno; si no, 400 | declarar el tipo o `RELATIONS` |
| `relations` anidadas por debajo de un `morphTo` | se cargaba | 400 | — |
| más de 5 niveles en `relations` | se cargaba | 400 | `filtering.max_relation_depth` |
| `relations` como objeto (`{"nombre": ...}`) en endpoints de relación | se aceptaba | 400 | — |
| ruta JSON con claves fuera de `[A-Za-z0-9_-]` en `oper`, `attr`/`eq`, `orderby` | se aceptaba | 400 | — |
| crear, actualizar y borrar por relación, `attach`, `detach`, `sync`, `toggle`, `updatePivot` | 500 | funcionan | — |
| `_relation`, `_scenario` del cliente en una ruta que los inyecta | ganaba el cliente | gana la ruta | — |
| `_scenario` ajeno a la acción (`none`, `sync` en `store`…) | sus reglas, a menudo ninguna | 400 | `validation.client_scenarios` |
| `_scenario` que las reglas no definen | 500 | 400 | — |
| `_specific` fuera del endpoint `validate` | solo se validaban las claves enviadas | se ignora | `validation.allow_specific` |
| `template` de PDF distinto de `pdf` | se renderizaba | 400 | `export.templates` |
| `filename` al exportar | tal cual; 500 con `/` o sin extensión | limpio, con extensión de hoja de cálculo o `pdf` | — |

### Qué revisar

1. **Las rutas de escritura de relaciones.** Respondían 500 y ahora escriben: revisa sus permisos y reglas.
2. Los modelos por los que pasa `relations`: cada relación anidada que se use debe estar en `RELATIONS`.
3. Los clientes que envían su propio `_scenario` a un endpoint que escribe: inyéctalo en la ruta
   (`inject:_scenario=...`) o decláralo en `validation.client_scenarios`. Incluye los escenarios que un
   middleware del proyecto añade a la petición. El endpoint `validate` los acepta todos.
4. Las vistas de PDF distintas de `pdf`, también si el proyecto llama a `exportPdf()`: decláralas.
