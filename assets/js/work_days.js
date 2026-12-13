// Civil dates use UTC arithmetic so a phone's timezone cannot shift a Manila workday.
if (!customElements.get('work-days')) {
    customElements.define('work-days', class extends HTMLElement {
        connectedCallback() {
            if (this.input) return;
            this.saved = new Map();
            const initial = JSON.parse(this.dataset.days || '[]');
            const worker = initial.length > 0;
            this.guided = this.hasAttribute('data-guided');
            if (!this.guided) this.style.display = 'block';
            this.innerHTML = `
                <div style="display:flex;gap:.8rem;flex-wrap:wrap;margin-block:1rem">
                    <label>Booking length<select name="booking_length" class="form-control"><option>Single-day</option><option>Multi-day</option></select></label>
                    <label>Start date<input type="date" class="form-control" data-start></label>
                    <label>End date<input type="date" class="form-control" data-end></label>
                </div>
                <small data-hint hidden>Choose up to 7 calendar days in Philippine time. Uncheck dates to skip them. Each workday can be up to 8 hours.</small>
                <div data-list></div>
                <p role="status" aria-live="polite"></p>
                <div aria-live="polite" data-availability></div><input type="hidden" name="work_days">`;
            this.mode = this.querySelector('select');
            this.start = this.querySelector('[data-start]');
            this.end = this.querySelector('[data-end]');
            this.list = this.querySelector('[data-list]');
            this.message = this.querySelector('p');
            this.input = this.querySelector('[name=work_days]');
            this.start.min = this.dataset.today;
            this.start.readOnly = !worker && !this.guided;
            if (this.guided) this.mode.parentElement.hidden = true;
            if (this.start.readOnly) this.querySelector('[data-hint]').textContent += ' Change your first appointment above to move the start date.';
            this.mode.disabled = worker || this.guided;
            this.mode.selectedIndex = worker ? 1 : 0;
            this.firstTime = '08:00';
            if (worker) {
                this.start.value = initial[0].scheduled_at.slice(0,10);
                this.end.value = initial.at(-1).scheduled_at.slice(0,10);
                for (const day of initial) {
                    this.saved.set(day.scheduled_at.slice(0,10), {
                        checked:true, time:day.scheduled_at.slice(11,16), hours:Number(day.duration_minutes)/60
                    });
                }
            }
            this.mode.onchange = () => this.draw();
            this.start.onchange = () => {
                if (this.start.value && (this.end.value <= this.start.value || this.end.value > this.offset(6))) this.end.value = '';
                this.draw();
            };
            this.end.onchange = () => this.draw();
            this.list.oninput = () => this.update();
            if (!this.guided) this.closest('form')?.addEventListener('submit', event => {
                if (!this.valid()) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    this.scrollIntoView({block:'center'});
                }
            },true);
            this.draw(worker);
        }

        setGuidedMode(enabled) {
            if (!this.guided || this.hidden === !enabled && this.mode.selectedIndex === Number(enabled)) return;
            this.hidden = !enabled;
            this.mode.selectedIndex = Number(enabled);
            this.draw();
        }

        selectStart(at) {
            if (!this.input || this.mode.disabled) return;
            const date = at.slice(0,10);
            this.firstTime = at.slice(11,16);
            const worker = this.input.form?.elements.worker_id?.value;
            if (this.start.value === date && this.lastTime === this.firstTime) {
                if (this.worker !== worker && this.input.value) this.update();
                this.worker = worker;
                return;
            }
            this.worker = worker;
            this.lastTime = this.firstTime;
            this.start.value = date;
            this.end.value = '';
            this.saved.clear();
            this.draw();
        }

        offset(days) {
            return new Date(Date.parse(this.start.value) + days * 86400000).toISOString().slice(0,10);
        }

        draw(restore = false) {
            const multi = this.mode.selectedIndex === 1;
            this.start.parentElement.hidden = this.end.parentElement.hidden = !multi;
            this.end.required = this.start.required = multi;
            this.end.disabled = this.start.disabled = !multi;
            this.querySelector('[data-hint]').hidden = !multi;
            this.list.replaceChildren();
            this.clearAvailability();
            this.message.textContent = this.input.value = '';
            if (!multi) return;
            if (!this.start.value) {
                this.message.textContent = this.guided ? 'Choose your project start date.' : 'Select the first appointment to set your start date.';
                return;
            }
            this.end.min = this.offset(1);
            this.end.max = this.offset(6);
            if (!this.end.value) this.end.value = this.end.min;
            if (this.end.value > this.end.max || this.end.value < this.end.min) {
                this.message.textContent = this.end.value > this.end.max
                    ? 'A booking can span a maximum of 7 calendar days. For longer projects, please create another booking.'
                    : 'Choose an end date after the first day.';
                return;
            }
            for (let i=0; i<7 && this.offset(i)<=this.end.value; i++) {
                const date = this.offset(i);
                const row = document.createElement('div');
                row.dataset.date = date;
                row.style.cssText = 'display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;border-bottom:1px solid var(--border);padding:.6rem 0';
                row.innerHTML = `<label style="flex:1;min-width:7rem"><input type="checkbox"> ${date}</label>
                    <label>Start<input type="time" step="1800" class="form-control"></label>
                    <label>Hours<input type="number" class="form-control" min="0.5" max="8" step="0.5" style="width:5.5rem"></label>`;
                const [check,time,hours] = row.querySelectorAll('input');
                const saved = this.saved.get(date);
                check.checked = saved?.checked ?? !restore;
                check.disabled = i===0 || date===this.end.value;
                if (check.disabled) check.checked = true;
                time.value = saved?.time || this.firstTime;
                time.readOnly = i===0 && this.start.readOnly;
                hours.value = saved?.hours ?? 2;
                this.list.append(row);
            }
            this.update();
        }

        update() {
            const days = [];
            let total = 0;
            let error = '';
            for (const row of this.list.children) {
                const [check,time,hours] = row.querySelectorAll('input');
                const date = row.dataset.date;
                this.saved.set(date,{checked:check.checked,time:time.value,hours:hours.value});
                time.disabled = hours.disabled = !check.checked;
                if (!check.checked) continue;
                const minutes = Number(hours.value)*60;
                if (!time.value || !time.validity.valid || !minutes || !hours.validity.valid ||
                    time.valueAsNumber + minutes*60000 > 22*3600000) {
                    error = 'Choose valid half-hour start times and up to 8 hours ending by 10 PM.';
                }
                days.push({scheduled_at:date+' '+time.value.slice(0,5)+':00',duration_minutes:minutes});
                total += minutes;
            }
            this.clearAvailability();
            this.input.value = error ? '' : JSON.stringify(days);
            this.message.textContent = error || days.length+' workdays · '+total/60+' hours · One project quotation';
            const form = this.input.form;
            const worker = form?.elements.worker_id?.value;
            if (!this.guided && !error && worker && form.dataset.suggestionsUrl) {
                const feedback = this.querySelector('[data-availability]');
                const body = new URLSearchParams({worker_id:worker,scheduling_mode:'specific',work_days:this.input.value});
                const controller = this.controller = new AbortController();
                feedback.textContent = 'Checking every workday…';
                this.timer = setTimeout(async () => {
                    try {
                        const response = await fetch(form.dataset.suggestionsUrl, {method:'POST',body,signal:controller.signal});
                        const result = await response.json();
                        if (controller.signal.aborted) return;
                        feedback.textContent = result.success ? 'All selected times are currently available.' : result.error;
                        this.unavailable = !result.success && response.ok;
                    } catch {
                        if (!controller.signal.aborted) feedback.textContent = 'Availability will be checked at submission.';
                    }
                },350);
            }
        }

        clearAvailability() {
            this.controller?.abort();
            clearTimeout(this.timer);
            this.unavailable = false;
            this.querySelector('[data-availability]').textContent = '';
        }

        valid() {
            return this.mode.selectedIndex === 0 || (!!this.input.value && !this.unavailable);
        }
    });
}
