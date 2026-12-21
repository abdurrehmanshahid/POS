<?php

use App\Models\Setting;
use App\Support\Contact;
use Livewire\Volt\Component;

new class extends Component {
    public string $name = '';
    public string $bank = '';
    public string $account = '';
    public string $iban = '';
    public int $nextSerial = 0;
    public string $leadWhatsapp = '';
    public string $leadWhatsappNumber = '';

    public function mount(): void
    {
        $s = Setting::current();
        $this->name = (string) $s->name;
        $this->bank = (string) $s->bank;
        $this->account = (string) $s->account;
        $this->iban = (string) $s->iban;
        $this->nextSerial = (int) $s->next_challan_serial;
        $this->leadWhatsapp = $s->leadWhatsappMessage();
        $this->leadWhatsappNumber = (string) $s->leadWhatsappNumberLocal();
    }

    public function save(): void
    {
        $number = trim($this->leadWhatsappNumber) === '' ? null : Contact::normalizePhone($this->leadWhatsappNumber);
        if (trim($this->leadWhatsappNumber) !== '' && $number === null) {
            $this->addError('leadWhatsappNumber', 'That is not a WhatsApp number we can use. Write it like 0326 8880109.');

            return;
        }

        // Persist to the single settings row. audit_logs is challan-scoped, so
        // nothing is written there, the toast just reflects the policy copy.
        Setting::current()->update([
            'name' => $this->name,
            'bank' => $this->bank,
            'account' => $this->account,
            'iban' => $this->iban,
            // The built-in wording is stored as "none of our own", so a later
            // improvement to it still reaches institutes that never changed it.
            'lead_whatsapp_message' => in_array(trim($this->leadWhatsapp), ['', Setting::DEFAULT_LEAD_WHATSAPP], true)
                ? null : mb_substr(trim($this->leadWhatsapp), 0, 2000),
            'lead_whatsapp_number' => $number,
        ]);

        $this->dispatch('bbt-toast', tone: 'ok', title: 'Settings saved', msg: 'Changes recorded in audit log');
    }
}; ?>

<div class="container-app anim-fade">
    <div style="margin-bottom:18px">
        <h2 style="font-size:var(--fs-xl);font-weight:800;color:var(--ink);letter-spacing:-.02em;margin:0">Settings</h2>
        <p style="font-size:var(--fs-sm);color:var(--muted);margin:5px 0 0">Institute identity, challan header and security</p>
    </div>

    {{-- Admin-only notice --}}
    <div style="display:flex;align-items:center;gap:10px;padding:11px 16px;background:var(--iris-bg);border:1px solid var(--border2);border-radius:12px;margin-bottom:22px">
        <x-icon name="lock" :size="17" style="color:var(--iris)" />
        <span style="font-size:var(--fs-sm);color:var(--iris);font-weight:600">Admin only. Changes to bank details and serials are recorded in the audit log.</span>
    </div>

    {{-- Institute & challan header --}}
    <div class="panel" style="margin-bottom:22px">
        <div class="panel-head"><x-icon name="settings" :size="18" style="color:var(--navy)" /><h3 class="panel-title">Institute &amp; challan header</h3></div>
        <div style="padding:22px">
            <div class="grid-2" style="margin-bottom:18px">
                <div>
                    <label class="label" for="s-name">Institute name</label>
                    <input id="s-name" class="input" type="text" wire:model="name" placeholder="Institute name">
                </div>
                <div>
                    <label class="label" for="s-bank">Bank name</label>
                    <input id="s-bank" class="input" type="text" wire:model="bank" placeholder="Bank name">
                </div>
                <div>
                    <label class="label" for="s-account">Account number</label>
                    <input id="s-account" class="input tnum" type="text" wire:model="account" placeholder="Account number">
                </div>
                <div>
                    <label class="label" for="s-iban">IBAN</label>
                    <input id="s-iban" class="input tnum" type="text" wire:model="iban" placeholder="PK00 XXXX 0000 0000 0000 0000">
                </div>
            </div>

            {{-- Next challan serial (read-only) --}}
            <div style="padding:14px 16px;background:var(--surface2);border:1px solid var(--border);border-radius:12px;display:flex;align-items:center;justify-content:space-between;gap:14px">
                <div>
                    <div class="label" style="margin-bottom:3px">Next challan serial</div>
                    <div style="font-size:var(--fs-xs);color:var(--muted)">System-generated &amp; atomic · cannot be reset by hand.</div>
                </div>
                <span class="tnum" style="font-size:var(--fs-md);font-weight:800;color:var(--ink);font-family:ui-monospace,'SF Mono',Menlo,monospace">{{ \App\Services\Sequences::challanNo($nextSerial) }}</span>
            </div>
        </div>
    </div>

    {{-- What the WhatsApp button on the Leads screen types out --}}
    <div class="panel" style="margin-bottom:22px">
        <div class="panel-head"><x-icon name="users" :size="18" style="color:var(--navy)" /><h3 class="panel-title">WhatsApp message to new leads</h3></div>
        <div style="padding:22px">
            <label class="label" for="s-lead-whatsapp-number">Institute WhatsApp number</label>
            <input id="s-lead-whatsapp-number" class="input tnum" type="tel" wire:model="leadWhatsappNumber" placeholder="0326 8880109" style="max-width:260px">
            @error('leadWhatsappNumber')<div style="font-size:var(--fs-xs);color:var(--danger,#b91c1c);margin-top:6px">{{ $message }}</div>@enderror
            <div style="font-size:var(--fs-xs);color:var(--muted);margin:8px 0 18px">
                Shown on the WhatsApp button so officers can check they are sending from it. Log this number into WhatsApp Business on one phone, then link each officer's computer to it with WhatsApp Web (Linked devices).
            </div>

            <label class="label" for="s-lead-whatsapp">Message</label>
            <textarea id="s-lead-whatsapp" class="input" rows="5" maxlength="2000" wire:model="leadWhatsapp"></textarea>
            <div style="font-size:var(--fs-xs);color:var(--muted);margin-top:8px">
                The WhatsApp button on the Leads screen opens a chat with the lead with this message already typed.
                <b>{name}</b>, <b>{course}</b>, <b>{institute}</b> and <b>{officer}</b> are replaced with the lead's name, the course they asked about, the institute name and the name of the officer sending it. It is sent from the WhatsApp number logged in on that officer's phone or computer. Clear the box to go back to the standard message.
            </div>
        </div>
    </div>

    {{-- Save --}}
    <div style="display:flex;justify-content:flex-end">
        <button class="btn btn-primary" wire:click="save">
            <x-icon name="check" :size="17" /> Save changes
        </button>
    </div>
</div>
