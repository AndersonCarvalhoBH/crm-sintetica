<?php
if (!headers_sent()) { header('Content-Type: text/html; charset=utf-8'); }
ini_set('default_charset', 'UTF-8');
// modal_novo_cliente.php
?>
<!-- Modal Novo Cliente -->
<div id="modalNovoCliente" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50">
    <div class="bg-white rounded-xl shadow-2xl w-full max-w-2xl mx-4 max-h-[90vh] overflow-y-auto">
        <div class="sticky top-0 bg-white border-b border-gray-200 px-6 py-4 flex items-center justify-between">
            <h2 class="text-xl font-bold text-gray-900">Novo Cliente</h2>
            <button onclick="window.fecharModalNovoCliente()" class="text-gray-400 hover:text-gray-600">
                <i class="fas fa-times text-xl"></i>
            </button>
        </div>
        
        <form id="formNovoCliente" class="p-6 space-y-4">
            <!-- Tipo de Pessoa -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">Tipo de Pessoa *</label>
                <div class="flex space-x-4">
                    <label class="flex items-center">
                        <input type="radio" name="personType" value="FISICA" checked onchange="window.alterarTipoPessoa()" class="mr-2">
                        <span class="text-sm">Pessoa Física</span>
                    </label>
                    <label class="flex items-center">
                        <input type="radio" name="personType" value="JURIDICA" onchange="window.alterarTipoPessoa()" class="mr-2">
                        <span class="text-sm">Pessoa Jurídica</span>
                    </label>
                </div>
            </div>

            <!-- Nome -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">Nome Completo *</label>
                <input type="text" id="clientName" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
            </div>

            <!-- CPF/CNPJ -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">
                    <span id="labelCpfCnpj">CPF *</span>
                </label>
                <div class="flex gap-2">
                    <input type="text" id="clientCpfCnpj" required class="flex-1 px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500" onblur="window.buscarDadosCnpj(this.value)" oninput="window.onCpfCnpjInput(this.value)">
                    <button type="button" id="btnBuscarCnpj" onclick="window.buscarDadosCnpj(document.getElementById('clientCpfCnpj').value, true)" class="hidden px-3.5 py-2 bg-slate-800 hover:bg-slate-900 text-white rounded-lg text-xs font-semibold transition items-center gap-1.5 shrink-0">
                        <i class="fas fa-search"></i> Buscar CNPJ
                    </button>
                </div>
                <p id="cnpjLookupStatus" class="hidden text-xs mt-1"></p>
            </div>

            <!-- Email -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">E-mail *</label>
                <input type="email" id="clientEmail" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
            </div>

            <!-- Telefone e Celular -->
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Telefone</label>
                    <input type="text" id="clientPhone" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Celular *</label>
                    <input type="text" id="clientMobile" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                </div>
            </div>

            <!-- CEP -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">CEP</label>
                <input type="text" id="clientCep" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500" onblur="buscarCep(this.value)">
            </div>

            <!-- Endereço -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">Endereço</label>
                <input type="text" id="clientAddress" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
            </div>

            <!-- Número e Complemento -->
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Número</label>
                    <input type="text" id="clientAddressNumber" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Complemento</label>
                    <input type="text" id="clientComplement" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                </div>
            </div>

            <!-- Bairro -->
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-2">Bairro</label>
                <input type="text" id="clientProvince" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
            </div>

            <!-- Cidade e Estado -->
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Cidade</label>
                    <input type="text" id="clientCity" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Estado</label>
                    <input type="text" id="clientState" maxlength="2" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                </div>
            </div>

            <!-- Canais de Cobrança -->
            <div class="bg-indigo-50/60 border border-indigo-200 rounded-xl p-3.5 space-y-2">
                <div class="flex items-center gap-2">
                    <i class="fas fa-bell text-indigo-600 text-xs"></i>
                    <span class="text-xs font-bold text-gray-900 uppercase tracking-wide">Canais de Cobrança Autorizados</span>
                </div>
                <div class="grid grid-cols-2 gap-3 pt-1">
                    <label class="flex items-center gap-2 p-2 bg-white rounded-lg border border-indigo-100 cursor-pointer text-xs font-medium text-gray-800">
                        <input type="checkbox" id="clientBillingNotifyEmail" checked class="rounded text-indigo-600 focus:ring-indigo-500">
                        <span><i class="fas fa-envelope text-blue-500 mr-1"></i> E-mail</span>
                    </label>
                    <label class="flex items-center gap-2 p-2 bg-white rounded-lg border border-indigo-100 cursor-pointer text-xs font-medium text-gray-800">
                        <input type="checkbox" id="clientBillingNotifyWhatsapp" checked class="rounded text-indigo-600 focus:ring-indigo-500">
                        <span><i class="fab fa-whatsapp text-emerald-500 mr-1"></i> WhatsApp</span>
                    </label>
                </div>
            </div>

            <!-- Botões -->
            <div class="flex justify-end space-x-3 pt-4 border-t border-gray-200">
                <button type="button" onclick="window.fecharModalNovoCliente()" class="px-6 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 transition text-sm font-medium">
                    Cancelar
                </button>
                <button type="submit" class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition text-sm font-medium">
                    <i class="fas fa-save mr-2"></i>Criar Cliente
                </button>
            </div>
        </form>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery.mask/1.14.16/jquery.mask.min.js"></script>
<script>
    // Funções globais para controle do modal
    window.showModalNovoCliente = function() {
        const modal = document.getElementById('modalNovoCliente');
        if (!modal) return;
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        
        // Aplica máscaras se jQuery e Mask Plugin estiverem carregados
        if (window.jQuery && window.jQuery.fn.mask) {
             $('#clientCpfCnpj').mask('000.000.000-00');
             $('#clientPhone').mask('(00) 0000-0000');
             $('#clientMobile').mask('(00) 00000-0000');
             $('#clientCep').mask('00000-000');
        }
    };

    window.fecharModalNovoCliente = function() {
        const modal = document.getElementById('modalNovoCliente');
        if (!modal) return;
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        const form = document.getElementById('formNovoCliente');
        if (form) form.reset();
        window._lastSearchedCnpj = '';
        const statusEl = document.getElementById('cnpjLookupStatus');
        if (statusEl) statusEl.classList.add('hidden');
        window.alterarTipoPessoa();
    };

    window.alterarTipoPessoa = function() {
        const selected = document.querySelector('input[name="personType"]:checked');
        if (!selected) return;
        const cpfCnpjInput = document.getElementById('clientCpfCnpj');
        const label = document.getElementById('labelCpfCnpj');
        const btnBuscar = document.getElementById('btnBuscarCnpj');
        const statusEl = document.getElementById('cnpjLookupStatus');
        if (!cpfCnpjInput || !label) return;

        if (selected.value === 'JURIDICA') {
            label.textContent = 'CNPJ *';
            if (btnBuscar) {
                btnBuscar.classList.remove('hidden');
                btnBuscar.classList.add('inline-flex');
            }
            if (window.jQuery && window.jQuery.fn.mask) {
                $('#clientCpfCnpj').mask('00.000.000/0000-00');
            }
        } else {
            label.textContent = 'CPF *';
            if (btnBuscar) {
                btnBuscar.classList.add('hidden');
                btnBuscar.classList.remove('inline-flex');
            }
            if (statusEl) statusEl.classList.add('hidden');
            if (window.jQuery && window.jQuery.fn.mask) {
                $('#clientCpfCnpj').mask('000.000.000-00');
            }
        }
        cpfCnpjInput.value = '';
        window._lastSearchedCnpj = '';
    };

    window._lastSearchedCnpj = '';

    window.onCpfCnpjInput = function(val) {
        const selected = document.querySelector('input[name="personType"]:checked');
        if (!selected || selected.value !== 'JURIDICA') return;
        const digits = String(val || '').replace(/\D/g, '');
        if (digits.length === 14 && digits !== window._lastSearchedCnpj) {
            window.buscarDadosCnpj(digits, false);
        }
    };

    function formatarTelefoneBr(raw) {
        const d = String(raw || '').replace(/\D/g, '');
        if (d.length === 11) return d.replace(/(\d{2})(\d{5})(\d{4})/, '($1) $2-$3');
        if (d.length === 10) return d.replace(/(\d{2})(\d{4})(\d{4})/, '($1) $2-$3');
        return '';
    }

    window.buscarDadosCnpj = async function(rawCnpj, force = false) {
        const selected = document.querySelector('input[name="personType"]:checked');
        if (!selected || selected.value !== 'JURIDICA') return;

        const cnpj = String(rawCnpj || '').replace(/\D/g, '');
        if (cnpj.length !== 14) return;
        if (!force && cnpj === window._lastSearchedCnpj) return;
        window._lastSearchedCnpj = cnpj;

        const statusEl = document.getElementById('cnpjLookupStatus');
        const btnBuscar = document.getElementById('btnBuscarCnpj');
        const setStatus = (html, cls) => {
            if (!statusEl) return;
            statusEl.className = 'text-xs mt-1 ' + cls;
            statusEl.innerHTML = html;
            statusEl.classList.remove('hidden');
        };

        setStatus('<i class="fas fa-spinner fa-spin mr-1"></i>Buscando dados na Receita Federal...', 'text-blue-600 font-medium');
        if (btnBuscar) btnBuscar.disabled = true;

        try {
            let normalized = null;

            // 1. Tenta BrasilAPI
            try {
                const res = await fetch(`https://brasilapi.com.br/api/cnpj/v1/${cnpj}`);
                if (res.ok) {
                    const d = await res.json();
                    if (d && (d.razao_social || d.nome_fantasia)) {
                        const logradouro = [d.descricao_tipo_de_logradouro, d.logradouro].filter(Boolean).join(' ').trim();
                        normalized = {
                            name: d.razao_social || d.nome_fantasia || '',
                            email: d.email || '',
                            phone1: d.ddd_telefone_1 || '',
                            phone2: d.ddd_telefone_2 || '',
                            cep: d.cep || '',
                            address: logradouro || d.logradouro || '',
                            number: d.numero || '',
                            complement: d.complemento || '',
                            province: d.bairro || '',
                            city: d.municipio || '',
                            state: d.uf || ''
                        };
                    }
                }
            } catch (_) {}

            // 2. Fallback: public.cnpj.ws
            if (!normalized) {
                const res2 = await fetch(`https://publica.cnpj.ws/cnpj/${cnpj}`);
                if (res2.ok) {
                    const d2 = await res2.json();
                    const est = d2.estabelecimento || {};
                    if (d2 && (d2.razao_social || est.nome_fantasia)) {
                        const logradouro = [est.tipo_logradouro, est.logradouro].filter(Boolean).join(' ').trim();
                        normalized = {
                            name: d2.razao_social || est.nome_fantasia || '',
                            email: est.email || '',
                            phone1: (est.ddd1 && est.telefone1) ? (est.ddd1 + est.telefone1) : '',
                            phone2: (est.ddd2 && est.telefone2) ? (est.ddd2 + est.telefone2) : '',
                            cep: est.cep || '',
                            address: logradouro || est.logradouro || '',
                            number: est.numero || '',
                            complement: est.complemento || '',
                            province: est.bairro || '',
                            city: est.cidade?.nome || '',
                            state: est.estado?.sigla || ''
                        };
                    }
                }
            }

            if (!normalized) {
                setStatus('<i class="fas fa-exclamation-triangle mr-1"></i>CNPJ não encontrado automaticamente. Preencha os dados manualmente.', 'text-amber-600');
                return;
            }

            const setVal = (id, val) => {
                const el = document.getElementById(id);
                if (el && val) el.value = val;
            };

            if (normalized.name) setVal('clientName', normalized.name);
            if (normalized.email && !document.getElementById('clientEmail').value) {
                setVal('clientEmail', normalized.email.toLowerCase());
            }

            const tel1Fmt = formatarTelefoneBr(normalized.phone1);
            const tel2Fmt = formatarTelefoneBr(normalized.phone2);
            const digits1 = String(normalized.phone1 || '').replace(/\D/g, '');
            const digits2 = String(normalized.phone2 || '').replace(/\D/g, '');

            if (tel1Fmt) {
                if (digits1.length === 11) {
                    setVal('clientMobile', tel1Fmt);
                } else {
                    setVal('clientPhone', tel1Fmt);
                    if (!document.getElementById('clientMobile').value && !tel2Fmt) {
                        setVal('clientMobile', tel1Fmt);
                    }
                }
            }
            if (tel2Fmt) {
                if (digits2.length === 11 || !document.getElementById('clientMobile').value) {
                    setVal('clientMobile', tel2Fmt);
                } else if (!document.getElementById('clientPhone').value) {
                    setVal('clientPhone', tel2Fmt);
                }
            }

            const cepDigits = String(normalized.cep || '').replace(/\D/g, '');
            if (cepDigits.length === 8) {
                setVal('clientCep', cepDigits.replace(/(\d{5})(\d{3})/, '$1-$2'));
            }
            setVal('clientAddress', normalized.address);
            setVal('clientAddressNumber', normalized.number);
            setVal('clientComplement', normalized.complement);
            setVal('clientProvince', normalized.province);
            setVal('clientCity', normalized.city);
            setVal('clientState', normalized.state);

            setStatus('<i class="fas fa-check-circle mr-1"></i>Dados preenchidos automaticamente via Receita Federal!', 'text-emerald-600 font-medium');
        } catch (err) {
            console.error('Erro ao buscar CNPJ:', err);
            setStatus('<i class="fas fa-exclamation-triangle mr-1"></i>Não foi possível consultar o CNPJ agora.', 'text-amber-600');
        } finally {
            if (btnBuscar) btnBuscar.disabled = false;
        }
    };

    // Handler de Envio do Formulário
    document.getElementById('formNovoCliente').addEventListener('submit', async function(e) {
        e.preventDefault();
        
        const btnSubmit = this.querySelector('button[type="submit"]');
        const originalText = btnSubmit.innerHTML;
        btnSubmit.disabled = true;
        btnSubmit.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>Salvando...';

        const personType = document.querySelector('input[name="personType"]:checked').value;
        const name = document.getElementById('clientName').value;
        const cpfCnpj = document.getElementById('clientCpfCnpj').value;
        const email = document.getElementById('clientEmail').value;
        const phone = document.getElementById('clientPhone').value;
        const mobile = document.getElementById('clientMobile').value;
        const cep = document.getElementById('clientCep').value;
        const address = document.getElementById('clientAddress').value;
        const number = document.getElementById('clientAddressNumber').value;
        const complement = document.getElementById('clientComplement').value;
        const province = document.getElementById('clientProvince').value;
        const city = document.getElementById('clientCity').value;
        const state = document.getElementById('clientState').value;

        const formData = new FormData();
        formData.append('personType', personType);
        formData.append('name', name);
        formData.append('cpfCpf', cpfCnpj); // Manter nomes antigos para compatibilidade api
        formData.append('email', email);
        formData.append('phone', phone);
        formData.append('mobile', mobile);
        formData.append('cep', cep);
        formData.append('address', address);
        formData.append('addressNumber', number);
        formData.append('complement', complement);
        formData.append('province', province);
        formData.append('city', city);
        formData.append('state', state);
        formData.append('billing_notify_email', document.getElementById('clientBillingNotifyEmail')?.checked ? '1' : '0');
        formData.append('billing_notify_whatsapp', document.getElementById('clientBillingNotifyWhatsapp')?.checked ? '1' : '0');

        try {
            const response = await fetch('api_clients.php?action=create', {
                method: 'POST',
                body: formData
            });
            const data = await response.json();

            if (data.success) {
                if (data.warning) {
                    Swal.fire({
                        title: 'Cliente criado!',
                        html: `Cliente cadastrado com sucesso.<br><br><small style="color:#b45309">⚠️ ${data.warning}</small>`,
                        icon: 'warning',
                        confirmButtonText: 'OK'
                    });
                } else {
                    Swal.fire('Sucesso!', data.message || 'Cliente cadastrado com sucesso.', 'success');
                }
                window.fecharModalNovoCliente();
                if (typeof loadClients === 'function') {
                    loadClients();
                }
            } else {
                Swal.fire('Erro', data.message || 'Erro ao cadastrar cliente.', 'error');
            }
        } catch (error) {
            console.error(error);
            Swal.fire('Erro', 'Erro de conexão.', 'error');
        } finally {
            btnSubmit.disabled = false;
            btnSubmit.innerHTML = originalText;
        }
    });

    // Busca de CEP (ViaCEP)
    async function buscarCep(cep) {
        cep = cep.replace(/\D/g, '');
        if (cep.length !== 8) return;

        try {
            const response = await fetch(`https://viacep.com.br/ws/${cep}/json/`);
            const data = await response.json();

            if (!data.erro) {
                document.getElementById('clientAddress').value = data.logradouro;
                document.getElementById('clientProvince').value = data.bairro;
                document.getElementById('clientCity').value = data.localidade;
                document.getElementById('clientState').value = data.uf;
                document.getElementById('clientAddressNumber').focus();
            }
        } catch (e) {
            console.error('Erro ao buscar CEP');
        }
    }
</script>
