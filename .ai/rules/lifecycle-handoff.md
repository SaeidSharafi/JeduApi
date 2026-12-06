---
paths:
  - 'app/**/{*Order*,*Enrollment*,*Provision*}.php'
  - 'app/Listeners/OrderStatusUpdateListener.php'
  - 'app/Jobs/Provisioning/**'
  - 'tests/**'
---

# Lifecycle handoff tests

Status changes are not the feature. The next stage consuming the new state is.

## When this applies
Any change that can move an `Order`, `OrderItem`, `Enrollment`, provisioning attempt, or access state into a terminal/fulfilling state, or that changes what happens after `OrderStatusUpdatedEvent` / `PaymentCompletedEvent`.

## Required test
For **every entry point** that can reach the terminal state, assert the downstream artifact the next stage needs, not just the fields the action changed.

For an order becoming `COMPLETED`, the minimum assertions are:

- the order item is `COMPLETED`;
- an `Enrollment` exists for that item and is `ACTIVE`;
- the reservation was consumed exactly once;
- repeating the transition does not create a second enrollment or consume twice;
- when the provider plan is ready, a provisioning attempt/job is queued.

Do not stop at `order.status` and `item.status`. Those can be correct while the item has no enrollment and the provisioning listener silently skips it.

## Enumerate writers, do not assume one path
Before writing the test, search for every writer of the terminal state and exercise each one, or prove they all delegate to one shared method:

```bash
rg "OrderStatusEnum::COMPLETED|OrderItemStatusEnum::COMPLETED" app
```

The order-completion entry points in this repo are:

- payment completion (`OrderStatusService::handlePaymentCompletion`);
- admin status update (`UpdateOrderAction`);
- admin approval (`ApproveOrderAction`);
- admin creation directly as `COMPLETED` (`CreateOrderAction`).

When one entry point is fixed, check the others before considering the bug closed.

## Do not let doubles hide the handoff
`Event::fake([OrderStatusUpdatedEvent::class])` proves only the dispatch call. It does not prove the listener can consume the state.

If the event is faked in an action test, either:

- invoke the real listener in the same test, or
- add a second test for the listener with a real enrollment and `Queue::fake()` asserting the provisioning job.

Prefer a parameterized test over the entry points so a new completion path cannot be added without extending the dataset.

## Review question
“If this status change is the last thing that runs, what does the next worker see?” If the answer is “an item with no enrollment” or “a completed order with no provisioning attempt,” the test is missing.
