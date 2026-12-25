import './bootstrap';

const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
const jsonRequestHeaders = () => ({
    'Content-Type': 'application/json',
    Accept: 'application/json',
    'X-CSRF-TOKEN': csrfToken || '',
});
const root = document.querySelector('[data-dashboard-root]');

if (root) {
    const merchantId = root.dataset.merchantId;
    const numberFormat = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 0 });
    const currencyFormat = new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency: 'INR',
        maximumFractionDigits: 0,
    });

    const formatUnits = (value) => numberFormat.format(Number(value) || 0);
    const formatBillingCycle = (cycle) => cycle === 'ten_minutes' ? 'every 10 minutes' : cycle;
    const showError = (message) => {
        const errorPanel = document.querySelector('#dashboard-error');
        if (errorPanel) {
            errorPanel.textContent = message;
            errorPanel.hidden = false;
        }
    };

    const merchantSelect = document.querySelector('#merchant-select');
    merchantSelect?.addEventListener('change', () => {
        const url = new URL(window.location.href);
        url.searchParams.set('merchant_id', merchantSelect.value);
        window.location.assign(url);
    });

    const managementForms = document.querySelector('#management-forms');
    const formToggles = [
        [document.querySelector('#toggle-plan-form'), document.querySelector('#plan-form-panel')],
        [document.querySelector('#toggle-subscription-form'), document.querySelector('#subscription-form-panel')],
    ];
    formToggles.forEach(([button, panel]) => {
        button?.addEventListener('click', () => {
            panel.hidden = !panel.hidden;
            button.setAttribute('aria-expanded', String(!panel.hidden));
            managementForms.hidden = formToggles.every(([, item]) => item.hidden);
            if (!panel.hidden) {
                panel.querySelector('input, select')?.focus();
            }
        });
    });

    const customerSelect = document.querySelector('#subscription-customer');
    const planSelect = document.querySelector('#subscription-plan');
    const appendCustomerOption = (customer, select = false) => {
        const option = document.createElement('option');
        option.value = customer.id;
        option.textContent = `${customer.name} · ${customer.email}`;
        customerSelect.append(option);
        customerSelect.disabled = false;
        if (select) {
            customerSelect.value = String(customer.id);
        }
    };
    const appendPlanOption = (plan, select = false) => {
        const option = document.createElement('option');
        option.value = plan.id;
        option.textContent =
            `${plan.name} · ${formatBillingCycle(plan.billing_cycle)} · ${formatUnits(plan.included_units)} included`;
        planSelect.append(option);
        planSelect.disabled = false;
        if (select) {
            planSelect.value = String(plan.id);
        }
    };
    const replaceSelectOptions = (select, rows, emptyLabel, appendOption) => {
        select.replaceChildren();
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = rows.length ? `Select ${emptyLabel}` : `No ${emptyLabel} available`;
        select.append(placeholder);
        rows.forEach((row) => appendOption(row));
        select.disabled = rows.length === 0;
    };
    const responseError = (data, fallback) => {
        const validationMessage = Object.values(data.errors || {}).flat()[0];
        return validationMessage || data.message || fallback;
    };
    const loadMerchantOptions = async () => {
        try {
            const [plansResponse, customersResponse] = await Promise.all([
                fetch(`/api/merchants/${encodeURIComponent(merchantId)}/plans`, { headers: { Accept: 'application/json' } }),
                fetch(`/api/merchants/${encodeURIComponent(merchantId)}/customers`, { headers: { Accept: 'application/json' } }),
            ]);
            const [plans, customers] = await Promise.all([plansResponse.json(), customersResponse.json()]);
            if (!plansResponse.ok) {
                throw new Error(responseError(plans, 'Merchant plans could not be loaded.'));
            }
            if (!customersResponse.ok) {
                throw new Error(responseError(customers, 'Merchant customers could not be loaded.'));
            }

            replaceSelectOptions(planSelect, plans, 'a plan', appendPlanOption);
            replaceSelectOptions(customerSelect, customers, 'a customer', appendCustomerOption);
            document.querySelector('#subscription-form-hint').textContent =
                plans.length && customers.length
                    ? 'Choose a registered customer and one of this merchant’s plans.'
                    : 'Register a customer and create a plan before starting a subscription.';
        } catch (requestError) {
            showError(requestError instanceof Error ? requestError.message : 'Merchant options could not be loaded.');
        }
    };

    const planForm = document.querySelector('#create-plan-form');
    planForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const submitButton = planForm.querySelector('button[type="submit"]');
        const feedback = document.querySelector('#plan-form-feedback');
        const formData = new FormData(planForm);
        const name = formData.get('name').toString().trim();
        const basePrice = Number(formData.get('base_price'));
        const overageRate = Number(formData.get('overage_rate'));
        if (!Number.isFinite(basePrice) || !Number.isFinite(overageRate)) {
            feedback.className = 'management-feedback is-error';
            feedback.textContent = 'Enter valid prices for this plan.';
            feedback.hidden = false;
            return;
        }

        const plan = {
            name,
            base_price_cents: Math.round(basePrice * 100),
            billing_cycle: formData.get('billing_cycle'),
            included_units: Number(formData.get('included_units')),
            overage_rate_cents: Math.round(overageRate * 100),
        };
        submitButton.disabled = true;
        feedback.hidden = true;

        try {
            const response = await fetch(`/api/merchants/${encodeURIComponent(merchantId)}/plans`, {
                method: 'POST',
                headers: jsonRequestHeaders(),
                body: JSON.stringify(plan),
            });
            const result = await response.json();
            if (!response.ok) {
                throw new Error(responseError(result, 'Plan could not be created.'));
            }

            appendPlanOption(result, true);
            planForm.reset();
            feedback.className = 'management-feedback is-success';
            feedback.textContent = `${result.name} is ready for this merchant’s subscriptions.`;
            feedback.hidden = false;
        } catch (requestError) {
            feedback.className = 'management-feedback is-error';
            feedback.textContent = requestError instanceof Error ? requestError.message : 'Plan could not be created.';
            feedback.hidden = false;
        } finally {
            submitButton.disabled = false;
        }
    });

    const subscriptionForm = document.querySelector('#create-subscription-form');
    subscriptionForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const submitButton = subscriptionForm.querySelector('button[type="submit"]');
        const feedback = document.querySelector('#subscription-form-feedback');
        const customerOption = customerSelect.selectedOptions[0];
        const planOption = planSelect.selectedOptions[0];
        const customerId = customerSelect.value;
        const planId = planSelect.value;
        const customerName = customerOption.textContent.split(' · ')[0];
        const planName = planOption.textContent.split(' · ')[0];
        submitButton.disabled = true;
        feedback.hidden = true;

        try {
            const response = await fetch(`/api/merchants/${encodeURIComponent(merchantId)}/subscriptions`, {
                method: 'POST',
                headers: jsonRequestHeaders(),
                body: JSON.stringify({ customer_id: Number(customerId), plan_id: Number(planId) }),
            });
            const result = await response.json();
            if (!response.ok) {
                throw new Error(responseError(result, 'Subscription could not be created.'));
            }

            customerOption.disabled = true;
            subscriptionForm.reset();
            feedback.className = 'management-feedback is-success';
            feedback.textContent = `${customerName} is now subscribed to ${planName}.`;
            feedback.hidden = false;
            loadDashboard();
        } catch (requestError) {
            feedback.className = 'management-feedback is-error';
            feedback.textContent = requestError instanceof Error ? requestError.message : 'Subscription could not be created.';
            feedback.hidden = false;
        } finally {
            submitButton.disabled = false;
        }
    });

    const customerFormPanel = document.querySelector('#customer-registration');
    const customerFormToggle = document.querySelector('#toggle-customer-form');
    customerFormToggle?.addEventListener('click', () => {
        customerFormPanel.hidden = !customerFormPanel.hidden;
        customerFormToggle.setAttribute('aria-expanded', String(!customerFormPanel.hidden));
        if (!customerFormPanel.hidden) {
            document.querySelector('#new-customer-name').focus();
        }
    });

    const customerForm = document.querySelector('#customer-registration-form');
    customerForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const submitButton = customerForm.querySelector('button[type="submit"]');
        const feedback = document.querySelector('#customer-registration-feedback');
        const customer = Object.fromEntries(new FormData(customerForm).entries());
        submitButton.disabled = true;
        feedback.hidden = true;

        try {
            const response = await fetch(`/api/merchants/${encodeURIComponent(merchantId)}/customers`, {
                method: 'POST',
                headers: jsonRequestHeaders(),
                body: JSON.stringify(customer),
            });
            const result = await response.json();
            if (!response.ok) {
                const validationMessage = Object.values(result.errors || {}).flat()[0];
                throw new Error(validationMessage || result.message || 'Customer registration failed.');
            }

            appendCustomerOption(result, true);
            customerForm.reset();
            feedback.className = 'customer-feedback is-success';
            feedback.textContent = `${result.name} is registered under this merchant.`;
            feedback.hidden = false;
        } catch (requestError) {
            feedback.className = 'customer-feedback is-error';
            feedback.textContent = requestError instanceof Error ? requestError.message : 'Customer registration failed.';
            feedback.hidden = false;
        } finally {
            submitButton.disabled = false;
        }
    });

    const createSvgElement = (name, attributes) => {
        const element = document.createElementNS('http://www.w3.org/2000/svg', name);
        Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, String(value)));
        return element;
    };

    const renderUsageChart = (trend) => {
        const svg = document.querySelector('#usage-chart');
        const rows = Array.isArray(trend) ? trend : [];
        svg.replaceChildren();

        const width = 720;
        const height = 220;
        const left = 8;
        const right = 8;
        const top = 12;
        const bottom = 12;
        const values = rows.map((row) => Math.max(0, Number(row.units) || 0));
        const maximum = Math.max(1, ...values);
        const points = values.map((value, index) => {
            const x = left + index * ((width - left - right) / Math.max(1, values.length - 1));
            const y = top + ((maximum - value) / maximum) * (height - top - bottom);
            return [x, y];
        });

        for (let index = 0; index <= 4; index++) {
            const x = left + index * ((width - left - right) / 4);
            svg.append(createSvgElement('line', {
                x1: x,
                y1: top,
                x2: x,
                y2: height - bottom,
                class: 'chart-grid-line',
            }));
        }
        for (let index = 0; index <= 3; index++) {
            const y = top + index * ((height - top - bottom) / 3);
            svg.append(createSvgElement('line', {
                x1: left,
                y1: y,
                x2: width - right,
                y2: y,
                class: 'chart-grid-line chart-grid-horizontal',
            }));
        }

        if (points.length) {
            const baseline = height - bottom;
            const line = points.map(([x, y], index) => `${index === 0 ? 'M' : 'L'} ${x} ${y}`).join(' ');
            const area = `${line} L ${points.at(-1)[0]} ${baseline} L ${points[0][0]} ${baseline} Z`;
            svg.append(createSvgElement('path', { d: area, class: 'chart-area' }));
            svg.append(createSvgElement('path', { d: line, class: 'chart-line' }));
        }

        const total = values.reduce((sum, value) => sum + value, 0);
        document.querySelector('#trend-total').textContent = `${formatUnits(total)} units total`;
        document.querySelector('#trend-start').textContent = rows[0] ? formatChartDate(rows[0].date) : '—';
        document.querySelector('#trend-end').textContent = rows.at(-1) ? formatChartDate(rows.at(-1).date) : '—';
    };

    const formatChartDate = (value) => new Intl.DateTimeFormat('en', {
        day: 'numeric',
        month: 'short',
    }).format(new Date(`${value}T00:00:00`));

    const renderCustomers = (customers) => {
        const body = document.querySelector('#top-customers');
        body.replaceChildren();
        if (!customers?.length) {
            const row = document.createElement('tr');
            const cell = document.createElement('td');
            cell.colSpan = 3;
            cell.className = 'table-message';
            cell.textContent = 'No customer usage in this cycle yet.';
            row.append(cell);
            body.append(row);
            return;
        }

        customers.forEach((customer) => {
            const row = document.createElement('tr');
            const name = document.createElement('td');
            const usage = document.createElement('td');
            const allowance = document.createElement('td');
            name.textContent = customer.customer_name;
            usage.textContent = `${formatUnits(customer.usage_units)} units`;
            allowance.textContent = customer.allowance_percent === null
                ? 'No allowance'
                : `${formatUnits(customer.allowance_percent)}%`;
            row.append(name, usage, allowance);
            body.append(row);
        });
    };

    const renderChurnRisk = (customers) => {
        const list = document.querySelector('#churn-risk');
        list.replaceChildren();
        document.querySelector('#risk-count').textContent = formatUnits(customers.length);

        if (!customers.length) {
            const item = document.createElement('li');
            item.className = 'risk-empty';
            item.textContent = 'No customers currently meet the churn-risk threshold.';
            list.append(item);
            return;
        }

        customers.forEach((customer) => {
            const drop = Math.round(
                (1 - customer.current_period_units / customer.previous_period_units) * 100,
            );
            const item = document.createElement('li');
            item.textContent = `${customer.customer_name} · ${formatUnits(drop)}% drop`;
            list.append(item);
        });
    };

    const loadDashboard = async () => {
        try {
            const response = await fetch(`/api/merchants/${encodeURIComponent(merchantId)}/dashboard`, {
                headers: { Accept: 'application/json' },
            });
            const data = await response.json();
            if (!response.ok) {
                throw new Error(data.message || 'Dashboard data could not be loaded.');
            }

            const usage = Number(data.current_cycle_usage_units) || 0;
            const allowance = Number(data.current_cycle_included_units) || 0;
            const percent = allowance > 0 ? (usage / allowance) * 100 : 0;
            document.querySelector('#cycle-usage').textContent =
                `${formatUnits(usage)} / ${formatUnits(allowance)} units`;
            document.querySelector('#usage-meter-fill').style.width = `${Math.min(100, percent)}%`;
            document.querySelector('#usage-percent').textContent = allowance > 0
                ? `${formatUnits(percent)}% of included allowance`
                : 'No included allowance';
            document.querySelector('#projected-revenue').textContent =
                currencyFormat.format((Number(data.projected_overage_revenue_cents) || 0) / 100);
            document.querySelector('#active-plan').textContent = data.active_plan_summary || 'No active plan';

            renderCustomers(data.top_cycle_customers);
            renderChurnRisk(data.churn_risk_customers || []);
            renderUsageChart(data.daily_usage_trend);

            const updatedAt = document.querySelector('#updated-at');
            updatedAt.lastElementChild.textContent = data.usage_as_of
                ? `Updated ${new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit' }).format(new Date(data.usage_as_of))}`
                : 'Live data';
            document.querySelector('#dashboard-error').hidden = true;
        } catch (requestError) {
            showError(requestError instanceof Error ? requestError.message : 'Dashboard data could not be loaded.');
            renderCustomers([]);
            renderChurnRisk([]);
            renderUsageChart([]);
        }
    };

    if (merchantId) {
        loadDashboard();
        loadMerchantOptions();
    }
}

const customerPortal = document.querySelector('[data-customer-portal]');
if (customerPortal) {
    const feedback = document.querySelector('#portal-feedback');
    const showPortalFeedback = (message, success = false) => {
        feedback.textContent = message;
        feedback.className = success ? 'portal-feedback is-success' : 'portal-feedback';
        feedback.hidden = false;
    };
    const errorMessage = (data, fallback) =>
        Object.values(data.errors || {}).flat()[0] || data.message || fallback;
    const formatPortalUnits = (value) => new Intl.NumberFormat('en-IN').format(Number(value) || 0);
    const formatPortalMoney = (cents) => new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency: 'INR',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format((Number(cents) || 0) / 100);
    const formatPortalDate = (value) => new Intl.DateTimeFormat(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    }).format(new Date(`${String(value).slice(0, 10)}T00:00:00`));

    const renderDailyUsage = (rows) => {
        const body = document.querySelector('#customer-daily-usage');
        body.replaceChildren();
        if (!rows?.length) {
            const row = document.createElement('tr');
            const empty = document.createElement('td');
            empty.colSpan = 2;
            empty.className = 'portal-empty-row';
            empty.textContent = 'No aggregated usage in this period yet.';
            row.append(empty);
            body.append(row);
            return;
        }

        rows.forEach((usage) => {
            const row = document.createElement('tr');
            const date = document.createElement('td');
            const units = document.createElement('td');
            date.textContent = formatPortalDate(usage.date);
            units.textContent = formatPortalUnits(usage.units);
            row.append(date, units);
            body.append(row);
        });
    };

    const renderInvoices = (invoices) => {
        const list = document.querySelector('#customer-invoices');
        list.replaceChildren();
        if (!invoices?.length) {
            const empty = document.createElement('p');
            empty.className = 'portal-empty-row';
            empty.textContent = 'Invoices appear after the billing cycle ends and queued usage is processed.';
            list.append(empty);
            return;
        }

        invoices.forEach((invoice) => {
            const item = document.createElement('article');
            item.className = 'invoice-history-item';

            const header = document.createElement('div');
            header.className = 'invoice-history-header';
            const title = document.createElement('strong');
            title.textContent = `Invoice #${invoice.id}`;
            const status = document.createElement('span');
            status.className = 'invoice-status';
            status.textContent = invoice.is_sample ? 'Sample' : invoice.status;
            header.append(title, status);

            const period = document.createElement('p');
            period.className = 'invoice-period';
            period.textContent = `${formatPortalDate(invoice.period_start)} – ${formatPortalDate(invoice.period_end)}`;

            const total = document.createElement('p');
            total.className = 'invoice-total';
            total.textContent = formatPortalMoney(invoice.total_amount_cents);
            item.append(header, period, total);

            const details = document.createElement('details');
            details.className = 'invoice-breakdown';
            const summary = document.createElement('summary');
            summary.textContent = 'View charge breakdown';
            const lines = document.createElement('ul');
            (invoice.lines || []).forEach((line) => {
                const row = document.createElement('li');
                row.textContent =
                    `${line.plan_name}: base ${formatPortalMoney(line.base_amount_cents)}, ` +
                    `${formatPortalUnits(line.usage_units)} / ${formatPortalUnits(line.included_units)} units, ` +
                    `${formatPortalUnits(line.overage_units)} overage units (${formatPortalMoney(line.overage_amount_cents)})`;
                lines.append(row);
            });
            details.append(summary, lines);
            item.append(details);
            list.append(item);
        });
    };

    const accountUrl = customerPortal.dataset.accountUrl;
    fetch(accountUrl, { headers: { Accept: 'application/json' } })
        .then(async (response) => {
            const account = await response.json();
            if (!response.ok) {
                throw new Error(errorMessage(account, 'Subscription usage could not be loaded.'));
            }
            if (account.subscription) {
                const usage = Number(account.subscription.usage_units) || 0;
                const allowance = Number(account.subscription.included_units) || 0;
                document.querySelector('#portal-usage').textContent =
                    `${formatPortalUnits(usage)} / ${formatPortalUnits(allowance)} units`;
            }
            renderDailyUsage(account.daily_usage);
            renderInvoices(account.invoices);
        })
        .catch((requestError) => {
            showPortalFeedback(requestError instanceof Error ? requestError.message : 'Subscription usage could not be loaded.');
        });

    const attachPlanForm = (formSelector, endpoint, successMessage) => {
        const form = document.querySelector(formSelector);
        form?.addEventListener('submit', async (event) => {
            event.preventDefault();
            const submitButton = form.querySelector('button[type="submit"]');
            const planId = form.querySelector('[name="plan_id"]').value;
            submitButton.disabled = true;
            feedback.hidden = true;

            try {
                const response = await fetch(endpoint, {
                    method: 'POST',
                    headers: jsonRequestHeaders(),
                    body: JSON.stringify({ plan_id: Number(planId) }),
                });
                const result = await response.json();
                if (!response.ok) {
                    throw new Error(errorMessage(result, 'Your subscription could not be updated.'));
                }

                showPortalFeedback(successMessage, true);
                window.location.reload();
            } catch (requestError) {
                showPortalFeedback(requestError instanceof Error ? requestError.message : 'Your subscription could not be updated.');
            } finally {
                submitButton.disabled = false;
            }
        });
    };

    attachPlanForm(
        '#subscribe-form',
        customerPortal.dataset.subscribeUrl,
        'Your subscription is active.',
    );
    attachPlanForm(
        '#change-plan-form',
        customerPortal.dataset.changePlanUrl,
        'Your plan has been updated.',
    );
}
