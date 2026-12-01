# Componenta State Machine

[English documentation](README.md)

Независимая библиотека конечных автоматов для PHP. Граф переходов определяется
один раз. Автомат получает текущее состояние и контекст, затем вычисляет
допустимый переход. Сам объект и его сохранённое состояние не изменяются.

Поддерживаются обычные и backed Enum, строковые и Enum-триггеры, неизменяемые
графы, условия переходов и диагностика отказов. Обязательных сторонних
зависимостей времени выполнения нет.

## Установка

PHP 8.4 или новее в пределах PHP 8.x. До публикации стабильного релиза:

```sh
composer config repositories.componenta-state-machine vcs https://github.com/componenta/state-machine.git
composer require componenta/state-machine:dev-main
```

После публикации стабильной версии: `composer require componenta/state-machine`.

## Быстрый старт

```php
use Componenta\StateMachine\{Definition, StateMachine, Transition};

enum OrderStatus { case Pending; case Paid; case Cancelled; }

$machine = new StateMachine(new Definition(OrderStatus::Pending, [
    new Transition(OrderStatus::Pending, 'pay', OrderStatus::Paid),
    new Transition(OrderStatus::Pending, 'cancel', OrderStatus::Cancelled),
]));

$current = OrderStatus::Pending;
$next = $machine->next($current, 'pay'); // OrderStatus::Paid
// $current по-прежнему OrderStatus::Pending.
```

Сохранение результата, проверка полномочий и согласование конкурентных
изменений — ответственность приложения, а не автомата.

## Условия и альтернативные переходы

Условие реализует `GuardInterface::evaluate(mixed $context): GuardDecision`.
Для простой функции можно использовать `CallbackGuard`:

```php
use Componenta\StateMachine\{CallbackGuard, GuardDecision};

$guard = new CallbackGuard(static fn (mixed $context): GuardDecision =>
    $context === true ? GuardDecision::allow() : GuardDecision::deny('payment-not-confirmed')
);

$edge = new Transition(OrderStatus::Pending, 'pay', OrderStatus::Paid, $guard);
```

Из одного состояния один триггер может вести в разные состояния, если все
такие переходы имеют условия. Проверяются все соответствующие условия ровно
один раз за оценку. Разрешение только одного перехода означает успех. Если
разрешено несколько, результат неоднозначен: первый подходящий переход не
выбирается автоматически. Дублирование переходов и безусловные альтернативы
отклоняются при создании графа.

[Исполняемый пример условных альтернатив](examples/basic.php).

## Публичный интерфейс

Все типы находятся в `Componenta\StateMachine`. PHPDoc-обобщения сохраняют
типы состояний и триггеров при статическом анализе.

| Метод | Назначение |
| --- | --- |
| `StateMachine::decide(state, trigger, context = null)` | Получить решение с результатами всех соответствующих проверок |
| `StateMachine::can(state, trigger, context = null)` | `true`, только если разрешён ровно один переход |
| `StateMachine::next(state, trigger, context = null)` | Следующее состояние или `TransitionRejectedException` |
| `StateMachine::decisionsFrom(state, context = null)` | Решения по всем триггерам текущего состояния, в том числе заблокированным |
| `Definition::states()` | Все варианты Enum в порядке объявления |
| `Definition::transitions()` | Все переходы графа в порядке объявления |
| `Definition::transitionsFrom(state)` | Исходящие переходы без проверки условий |
| `Definition::triggersFrom(state)` | Уникальные триггеры в порядке первого объявления |
| `Definition::candidates(state, trigger)` | Переходы по данной паре состояния и триггера без проверки условий |

`Definition::$initial` — явно заданное начальное состояние, а не текущее
состояние автомата. `Transition` содержит неизменяемые свойства `from`,
`trigger`, `to`, `guard`. Все состояния принадлежат одному классу Enum.
Граф допускает изолированные и конечные состояния, циклы, явно заданные
переходы в то же состояние и отсутствие переходов.

Строковые триггеры сравниваются по точным байтам с учётом регистра, Enum —
по классу и конкретному варианту. Строка и Enum с тем же backing value —
разные триггеры. Пустая строка и состояние чужого Enum недопустимы.

### Результаты и исключения

| `DecisionStatus` | Значение |
| --- | --- |
| `Allowed` | Разрешён ровно один переход |
| `Unavailable` | Переход не определён |
| `Blocked` | Все возможные переходы запрещены условиями |
| `Ambiguous` | Разрешено более одного перехода |

Решение `Decision` содержит `from`, `trigger`, `status`, `transition`
(только при единственном разрешённом переходе) и `evaluations` — результаты
проверки соответствующих переходов. У каждого `TransitionEvaluation` есть
`transition` и `verdict`; при отказе `GuardDecision::$reason` содержит причину.
Исключение `TransitionRejectedException` сохраняет решение в поле `decision`.
Некорректная конфигурация и недопустимые аргументы приводят к
`InvalidArgumentException`. Ошибки условия не превращаются в обычный отказ.

Автомат не кэширует результаты условий. Вызовы `can()` и `next()` подряд
проверят условия дважды. При необходимости одной проверки используйте
`decide()` или `next()`. Условия должны быть без побочных эффектов, а их
зависимости и контекст остаются под управлением приложения. Сериализация
графов, условий и решений средствами PHP намеренно не поддерживается.

## Границы ответственности

Библиотека не сохраняет состояние, не управляет транзакциями, не проверяет
полномочия, не публикует события и не выполняет действия при входе или выходе
из состояния. Она не реализует параллельные процессы, иерархические состояния
и таймеры. Решение не является гарантией, что состояние не изменилось в другом
процессе: при записи необходима проверка актуальности и бизнес-инвариантов.
Не передавайте чувствительные причины отказов внешним клиентам без обработки.

[Спецификация контрактов и исследование аналогов](docs/design.md).

## Разработка

```sh
composer install
composer test
composer analyse
php examples/basic.php
php tests/run.php
```

CI проверяет PHP 8.4 и 8.5, PHPStan и покрытие строк PHPUnit. Поведенческие
тесты включают все сочетания трёх альтернативных условий, некорректные графы,
идентичность триггеров и пересекающиеся вызовы Fiber.

[Лицензия MIT](LICENSE).
