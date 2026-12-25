# Upgrading to rest-generic-class 3.3 / Actualizar a rest-generic-class 3.3

## English

Corrections: requests that were answered with a wrong or silent result now get the right one, or a 400. An
existing `config/rest-generic-class.php` keeps working. Every switch below goes in it, or in the environment
if you publish it again.

### Responses that change

| Request | 3.2 | 3.3 | Switch to keep 3.2 |
| --- | --- | --- | --- |
| a list of ids in an `exists` rule of `ValidatesExistenceInDatabase` | passed if **one** existed | passes if **all** exist | — |
| a table with a composite primary key, addressed by its first column (`/prices/1`) | any row with it; update and delete wrote **all** of them | 400; address it by the whole key: `/prices/1,EUR`, or an object | `strict_composite_keys` |
| a write that answers `success: false` | the transaction was left open | rolled back | — |
| a write that fails, in a model of a connection that is not the default one | what was already written stayed | rolled back | — |
| `attach` in bulk | `attached`: positions `[0, 1]` | `attached`: ids `[2, 4]` | — |
| `sync`, `toggle` | `detached` could be an object `{"1": 3}` | always a list `[3]` | — |
| `updatePivot` in bulk | `null` from the second record on | every record | — |
| `updatePivot` with columns outside `pivotColumns` | written | ignored | declare them |
| `updatePivot` with nothing to update | 500 | 200, no change | — |
| a pivot item without the related id | left out | 400 | — |
| `oper` of a relation endpoint that is not understood | ignored: the list came back unfiltered | 400 | `filtering.reject_invalid_relation_filters` |
| `field\|operator\|value` in `oper` of a relation endpoint | ignored | works, as in the main list | — |
| `pageSize` negative or not a number | every row, or 500 | the default size | — |
| a list with a value of the wrong type for its column | 500 | the answer your handler gives to a `QueryException`, as in the other endpoints | `errors.expose_driver_detail` |
| Excel: text that starts with `=`, `+`, `-`, `@` | run as a formula | text, with a leading `'` | `export.escape_formulas` |
| Excel: `0` and `false` | empty cells | written | — |

### What to check

1. Clients that read, update or delete records of a table with a composite key: they must send the whole key.
   The columns are read from the database; `const COMPOSITE_KEY = ['product_id', 'currency']` on the model
   declares them instead. Bulk updates and deletes of such records **through a relation** are a 400.
2. Forms that send lists of ids: some that were accepted with ids that do not exist are now rejected.
3. Clients that read `attached` or `detached`.
4. An exception handler that treats `DatabaseErrorParserException`: lists now throw the `QueryException`.
5. A controller that overrides a write and opens its own transaction: it can use `$this->inTransaction()`.

### New

- `filtering.max_page_size` (`REST_MAX_PAGE_SIZE`): the largest page a client may ask for. No limit by default.
- `exists` rules only read the ids they are asked for, not the whole table. Their cache is off by default. If your
  published configuration turns it on, writes through Eloquent now refresh it; writes with the query builder,
  to pivot tables or from other applications are seen when it expires.

## Español

Correcciones: peticiones que respondían algo incorrecto, o callaban un fallo, ahora responden bien o con un 400.
Un `config/rest-generic-class.php` ya publicado sigue sirviendo. Los interruptores van en él, o en el entorno
si vuelves a publicarlo.

### Respuestas que cambian

| Petición | 3.2 | 3.3 | Interruptor para mantener 3.2 |
| --- | --- | --- | --- |
| lista de ids en una regla de existencia de `ValidatesExistenceInDatabase` | pasaba si existía **uno** | pasa si existen **todos** | — |
| tabla con clave primaria compuesta, por su primera columna (`/prices/1`) | cualquier fila que la tuviera; actualizar y borrar afectaban a **todas** | 400; se usa la clave completa: `/prices/1,EUR`, o un objeto | `strict_composite_keys` |
| una escritura que responde `success: false` | la transacción quedaba abierta | se revierte | — |
| una escritura que falla, en un modelo de una conexión que no es la predeterminada | lo ya escrito se quedaba | se revierte | — |
| `attach` en bloque | `attached`: posiciones `[0, 1]` | `attached`: ids `[2, 4]` | — |
| `sync`, `toggle` | `detached` podía ser un objeto `{"1": 3}` | siempre una lista `[3]` | — |
| `updatePivot` en bloque | `null` desde el segundo registro | todos los registros | — |
| `updatePivot` con columnas fuera de `pivotColumns` | se escribían | se ignoran | declararlas |
| `updatePivot` sin nada que actualizar | 500 | 200, sin cambios | — |
| un elemento de pivote sin el id relacionado | se omitía | 400 | — |
| `oper` de un endpoint de relación que no se entiende | se ignoraba: la lista volvía sin filtrar | 400 | `filtering.reject_invalid_relation_filters` |
| `campo\|operador\|valor` en `oper` de un endpoint de relación | se ignoraba | funciona, como en la lista principal | — |
| `pageSize` negativo o que no es un número | todas las filas, o 500 | el tamaño por defecto | — |
| una lista con un valor de tipo incorrecto para su columna | 500 | lo que tu manejador responda a una `QueryException`, como en los demás endpoints | `errors.expose_driver_detail` |
| Excel: texto que empieza por `=`, `+`, `-`, `@` | se ejecutaba como fórmula | texto, con `'` delante | `export.escape_formulas` |
| Excel: `0` y `false` | celdas vacías | se escriben | — |

### Qué revisar

1. Los clientes que leen, actualizan o borran registros de una tabla con clave compuesta: deben enviar la clave
   completa. Las columnas se leen de la base de datos; `const COMPOSITE_KEY = ['product_id', 'currency']` en el
   modelo las declara a mano. Actualizar o borrar en bloque esos registros **a través de una relación** es un 400.
2. Los formularios que envían listas de ids: algunas que se aceptaban con ids inexistentes ahora se rechazan.
3. Los clientes que leen `attached` o `detached`.
4. Un manejador de excepciones que trate `DatabaseErrorParserException`: las listas lanzan ahora la `QueryException`.
5. Un controlador que redefine una escritura y abre su propia transacción: puede usar `$this->inTransaction()`.

### Novedades

- `filtering.max_page_size` (`REST_MAX_PAGE_SIZE`): la página más grande que puede pedir un cliente. Sin límite por defecto.
- Las reglas de existencia leen solo los ids pedidos, no la tabla entera. Su caché viene desactivada. Si tu
  configuración publicada la activa, las escrituras con Eloquent ya la refrescan; las del query builder, las de
  tablas pivote y las de otras aplicaciones se ven cuando caduca.
