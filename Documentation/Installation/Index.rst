..  _installation:

============
Installation
============

..  _requirements:

Requirements
============

..  list-table::
    :header-rows: 1

    *   - Dependency
        - Version
    *   - PHP
        - 8.2, 8.3, 8.4
    *   - TYPO3
        - 13.4 LTS, 14.3 LTS
    *   - System extension
        - :composer:`typo3/cms-scheduler`

..  _installation-composer:

Composer installation
=====================

..  code-block:: bash

    composer require maikschneider/scheduler-as-code

The extension adds columns to :sql:`tx_scheduler_task`. Create them with
:bash:`extension:setup`, or with the database analyzer in the Install Tool:

..  code-block:: bash

    vendor/bin/typo3 extension:setup

There is nothing else to configure. Continue with :ref:`exporting your existing
tasks <usage-export>`.

..  _installation-migration:

Migrating an existing instance
==============================

:bash:`scheduler:export` links the exported tasks to their files only in the
database it runs on, usually a local copy. On staging and production the same
tasks exist without a link. The first import there does not create them a
second time; each new task file adopts a matching task instead:

*   The task is not linked to any file and not deleted.
*   It has the same type and the same parameters as the file, compared in the
    form :bash:`scheduler:export` writes them. Description, group, execution and
    the disabled state may differ; the file overwrites them.
*   If several tasks match, the one whose export equals the file wins, otherwise
    the one with the lowest uid. Each task is adopted by one file at most.

An adopted task keeps its uid and its run history and is marked
:guilabel:`Managed in file` from then on. Without a matching task, the file
creates a new one.

Tasks that no file adopts stay as they are and keep running. Find them in
:guilabel:`System > Scheduler`, they are the tasks without a badge, and delete
or disable the ones you no longer need. To manage one of them in a file instead,
add a task file for it; the next import adopts the task.
