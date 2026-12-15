Testing the project
===================

This guide explains how to use the resources provided by Toolkit to test your
project. You can list all resources available with the following command:

.. code-block::

   docker-compose exec web ./vendor/bin/run

Behat testing
-------------

To run behat tests you can make use of the ``toolkit:test-behat`` command. This will
re-generate your behat configuration from ``./behat.yml.dist`` and run it on your
current site installation.

New tests should be stored in ``./tests/features/`` folder, then they will be executed
automatically by toolkit task.

To run the behat tests:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:test-behat

CICD will pick the default profile to run against clone install and clean profile to run
against clean install.


* default profile: executed against clone-install
* clean profile: executed against clean-install

The default configuration for this is to have the following defined in your ``./behat.yml.dist`` file:

.. code-block:: yaml

   default:
     suites:
       default:
       ...
   clean:
     suites:
       default:
       ...

Commands to run before/after Behat tests
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

Additional commands can be run before and/or after the test. Such commands
should be defined in the configuration file `runner.yml.dist and/or runner.yml <runner-yml_>`_:

.. code-block:: yaml

   toolkit:
     test:
       behat:
         commands:
           before:
             - task: exec
               command: ls -la
             - ...
           after:
             - task: exec
               command: whoami
             - ...

Behat tests in CI
^^^^^^^^^^^^^^^^^^^^^^^^

In the CI, it is possible to run behat in parallel, to do so, the suites must be split like shown below:

.. code-block:: yaml

   default:
     suites:
       group_1:
         ...
       group_2:
         ...

Playwright testing
------------------

To run Playwright tests you can make use of the ``toolkit:test-playwright`` command.
New tests should be stored in the directory configured by
``toolkit.test.playwright.dir`` (``playwright-tests`` by default). This is a
Toolkit default, so projects do not need to define it unless they want to use a
different directory. To override it, set the value in ``runner.yml.dist`` or a
file under ``config/runner``. The ``toolkit.test.playwright.packages`` setting
can be used to pin or customize the package spec installed by the command:

.. code-block:: yaml

   toolkit:
     test:
       playwright:
         dir: custom-playwright-tests
         packages: '@playwright/test@^1'

The ``playwright.config.ts`` configuration file can be stored in this
directory. If a ``playwright.config.ts.dist`` template exists and the generated
configuration does not, ``toolkit:test-playwright`` creates it and replaces
Toolkit configuration tokens. Existing configuration is preserved.

When the Playwright executable is missing, ``toolkit:test-playwright`` uses
``pnpm`` in the configured directory to install the configured package (by
default ``@playwright/test``). It initializes a ``package.json`` if necessary,
restores existing dependencies when a manifest exists, and adds Playwright if
it is still missing. This creates or updates ``package.json`` and
``pnpm-lock.yaml``; commit those files to make subsequent CI installs
reproducible.

In CI, the command also installs Chromium and its system dependencies with
``playwright install --with-deps chromium``. It does not download browser
binaries locally. Developers can install Chromium locally with
``pnpm exec playwright install chromium`` from the Playwright directory.

To run the Playwright tests for the ``smoke-chromium`` project:

.. code-block::

   ./vendor/bin/run toolkit:test-playwright --project=smoke-chromium

The Playwright configuration can be generated from
``playwright-tests/playwright.config.ts.dist`` with:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:setup-playwright

The command processes the ``.dist`` file and replaces Toolkit configuration
tokens, just like ``toolkit:setup-behat``. If ``playwright.config.ts`` already
exists, it is left untouched, so any local customization is preserved. The
generated configuration is then used by ``toolkit:test-playwright``.

Define projects in ``playwright-tests/playwright.config.ts``. For example, this
configuration defines a ``smoke-chromium`` project that runs a specific test
file using the Desktop Chrome device:

.. code-block:: typescript

   projects: [
     {
       name: 'smoke-chromium',
       testMatch: /tests\/e2e\/ci\/smoke\.spec\.ts/,
       use: { ...devices['Desktop Chrome'] },
     },
   ],

PHPcs testing
-------------

To run coding standard tests you can make use of the ``toolkit:test-phpcs`` command:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:test-phpcs

If the configuration ``phpcs.xml`` file is not found, it will be created with the configurations
provided in the `runner.yml.dist and/or runner.yml <runner-yml_>`_ file.
You can manually generate the configuration file using the command ``toolkit:setup-phpcs``:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:setup-phpcs

The configuration file ``phpcs.xml`` will be validated by the command ``toolkit:check-phpcs-requirements``.
You can manually validate your configuration file:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:check-phpcs-requirements

This will enforce the usage of the following standards:

.. code-block::

   vendor/drupal/coder/coder_sniffer/Drupal
   vendor/drupal/coder/coder_sniffer/DrupalPractice
   vendor/ec-europa/toolkit/phpcs/QualityAssurance

These are the default configurations that can be overridden in the `runner.yml.dist and/or runner.yml <runner-yml_>`_ file.


.. code-block:: yaml

   toolkit:
     test:
       phpcs:
         mode: phpcs
         config: phpcs.xml
         ignore_annotations: 'false'
         show_sniffs: 'false'
         standards:
           - ./vendor/drupal/coder/coder_sniffer/Drupal
           - ./vendor/drupal/coder/coder_sniffer/DrupalPractice
           - ./vendor/ec-europa/toolkit/phpcs/QualityAssurance
         ignore_patterns:
           - vendor/
           - web/
           - node_modules/
           - config/
           - '*.min.css'
           - '*.min.js'
         triggered_by:
           - php
           - module
           - inc
           - theme
           - profile
           - install
           - yml
         files:
           - ./lib
           - ./resources
           - ./src

If you want to use GrumPHP, you need to require the dependency in your ``composer.json``
and set the phpcs mode in the configuration file `runner.yml.dist and/or runner.yml <runner-yml_>`_ as shown below:

.. code-block:: yaml

   toolkit:
     test:
       phpcs:
         mode: grumphp

This will first validate the configuration of your ``./grumphp.yml.dist``. The
correct configuration of this file contains the import of the qa conventions
like shown below:

.. code-block:: yaml

   imports:
     - { resource: vendor/ec-europa/qa-automation/dist/qa-conventions.yml }
   parameters:
     tasks.phpcs.ignore_patterns:
       - vendor/
       - web/
     tasks.phpcs.triggered_by:
       - php
       - module
       - inc
       - theme
       - install
       - yml
     extensions:
       - OpenEuropa\CodeReview\ExtraTasksExtension

Previously this was hardcoded in your composer.json. But if you want to be able
to override configuration from the qa convention you should remove that setting.
So if you have the following lines in your composer.json you should remove those
lines:

.. code-block:: json

   "grumphp": {
       "config-default-path": "vendor/ec-europa/qa-automation/dist/qa-conventions.yml"
   }

PHPcbf task is available (not with GrumPHP), to automatic fix your issues please run the following
command:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:run-phpcbf

PHPUnit testing
---------------

Use the ``toolkit:test-phpunit`` command to run PHPUnit tests. The command will
look for a ``phpunit.xml.dist`` or a  files, in the configured
locations. If ``phpunit.xml.dist`` is found, a ``phpunit.xml`` will be generated. If
``phpunit.xml.dist`` is missing but there's a ``phpunit.xml`` file, the latter is
used.

Tests should be organised according to `PHPUnit documentation <https://phpunit.readthedocs.io/en/9.5/organizing-tests.html#composing-a-test-suite-using-xml-configuration>`_.

To run the PHPUnit tests:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:test-phpunit

Commands to run before/after PHPUnit tests
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

Additional commands can be run before and/or after the test. Such commands
should be defined in the configuration file `runner.yml.dist and/or runner.yml <runner-yml_>`_:

.. code-block:: yaml

   toolkit:
     test:
       phpunit:
         commands:
           before:
             - task: exec
               command: ls -la
             - ...
           after:
             - task: exec
               command: whoami
             - ...

PHPMD testing
-------------

To run PHP Mess Detector tests you can make use of the ``toolkit:test-phpmd``
command. If the project does not have a ``phpmd.xml`` file in the root folder,
Toolkit will create the default config file.

To run the PHP Mess Detector checks:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:test-phpmd

These are the default configurations that can be overridden in the `runner.yml.dist and/or runner.yml <runner-yml_>`_ file.

.. code-block:: yaml

   toolkit:
     test:
       phpmd:
         config: phpmd.xml
         format: ansi
         ignore_patterns:
           - vendor/
           - web/
           - node_modules/
           - config/
         triggered_by:
           - php
           - module
           - inc
           - theme
           - install
         files:
           - lib
           - src

PHPStan testing
---------------

To run the PHPStan tests you can make use of the ``toolkit:test-phpstan`` command:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:test-phpstan

If the configuration ``phpstan.neon`` file is not found, it will be created with the configurations
provided in the `runner.yml.dist and/or runner.yml <runner-yml_>`_ file.

These are the default configurations that can be overridden in the `runner.yml.dist and/or runner.yml <runner-yml_>`_ file.

.. code-block:: yaml

   toolkit:
     test:
       phpstan:
         config: phpstan.neon
         level: '1'
         files: [ 'lib', 'src' ]
         ignores: [ 'vendor' ]
         memory_limit: ''
         options: ''

ESLint testing
--------------

Toolkit uses ESLint to validate the JS and YAML files.

To set up the ESLint you can make use of the ``toolkit:setup-eslint`` command.

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:setup-eslint

The command will make sure that the project has a ``package.json`` file, if not
it will be created and the needed packages will be installed.
If the configuration file ``.eslintrc.json`` is not found, it will be created with
the default configurations including the Drupal .eslintrc.json. The file
``.prettierignore`` will also be created.

These are the default configurations that can be overridden in the `runner.yml.dist and/or runner.yml <runner-yml_>`_ file.

.. code-block:: yaml

   toolkit:
     lint:
       eslint:
         config: .eslintrc.json
         packages: 'eslint-config-drupal eslint-plugin-yml'
         ignores: [ 'vendor/*', 'web/*', 'dist/*' ]
         extensions_yaml: [ '.yml', '.yaml' ]
         options_yaml: ''
         extensions_js: [ '.js' ]
         options_js: ''

ESLint JS testing
^^^^^^^^^^^^^^^^^

To run the ESLint JS tests you can make use of the ``toolkit:lint-js`` command:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:lint-js

ESLint YAML testing
^^^^^^^^^^^^^^^^^^^

To run the ESLint YAML tests you can make use of the ``toolkit:lint-yaml`` command:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:lint-yaml

CSpell testing
^^^^^^^^^^^^^^^^^^^

To run the CSpell tests you can make use of the ``toolkit:lint-cspell`` command:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:lint-cspell

These are the default configurations that can be overridden in the `runner.yml.dist and/or runner.yml <runner-yml_>`_ file.

.. code-block:: yaml

   toolkit:
     lint:
       cspell:
         config: '.cspell.json'
         files: 'lib/'
         options: '--dot --gitignore'

Behat lint testing
^^^^^^^^^^^^^^^^^^^

To run the Behat lint you can make use of the ``toolkit:lint-behat`` command:

.. code-block::

   docker-compose exec web ./vendor/bin/run toolkit:lint-behat

These are the default configurations that can be overridden in the `runner.yml.dist and/or runner.yml <runner-yml_>`_ file.

.. code-block:: yaml

   toolkit:
     lint:
       behat:
         config: 'gherkinlint.json'
         files: 'tests/features'

Testing in CI
-------------

Toolkit is full integrated with official pipeline that currently requires minimum
of 1 behat test and a clean report for phpcs check.

Any customization done in your project will be respected in pipeline build.
