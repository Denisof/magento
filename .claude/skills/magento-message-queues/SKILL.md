---
name: magento-message-queues
description: >
  Magento message queues: RabbitMQ, MySQL broker, async operations,
  bulk operations, multi-store queues, and broker migration.
allowed-tools: Read, Grep
user-invocable: false
---


Answer questions about Magento's Message Queue Framework (MQF).

## Files (9)

- `index.md` — MQF overview, supported brokers (RabbitMQ, ActiveMQ, MySQL)
- `configuration.md` — message queue configuration (communication.xml, queue_topology.xml, queue_consumer.xml, queue_publisher.xml)
- `async-configuration.md` — async-specific configuration
- `async-topics.md` — async topic definitions
- `bulk-operations.md` — bulk operation handling
- `bulk-operations-example.md` — bulk operation implementation example
- `migration.md` — migrating between message brokers
- `object-states.md` — object state management in queues
- `stores.md` — multi-store message queue setup

## Instructions

1. For general MQ questions → read index.md first
2. For "how to set up a consumer" → read configuration.md
3. For async API operations → read async-configuration.md + async-topics.md
4. For bulk import/export → read bulk-operations.md + example
5. Show XML configuration examples for queue setup.
6. Cite source file paths.
