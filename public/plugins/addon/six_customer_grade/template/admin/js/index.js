(function (window) {
  'use strict';
  var previousOnload = window.onload;
  window.onload = function () {
    var element = document.querySelector('.customer-grade');
    // V10 10.7.4 publishes comConfig and Axios as global lexical bindings.
    // They need not be properties on window.
    if (!element || typeof Vue === 'undefined' || typeof Axios === 'undefined' || typeof comConfig === 'undefined') {
      if (typeof previousOnload === 'function') previousOnload();
      return;
    }
    new Vue({
      components: { comConfig: comConfig },
      data: function () {
        return {
          tab:'grades', grades: [], loading: false, gradeError: '', competingProvider: '',
          policy:{auto_enabled:0,renew_enabled:0,valid_days:0,tiers:[]},policyError:'',policySaving:false,
          hosts:[],hostFilter:{client_id:null,product_id:null},hostTotal:0,hostPage:1,
          selectedHosts:[],hostError:'',hostVisible:false,hostAction:true,hostSaving:false,
          hostColumns:[{colKey:'selected',title:'选择',width:60},{colKey:'id',title:'实例 ID',width:90},
            {colKey:'username',title:'客户',width:170},{colKey:'product_name',title:'商品',minWidth:180},
            {colKey:'amount',title:'原金额 → 当前金额',width:180},{colKey:'enabled',title:'状态',width:90}],
          columns: [
            { colKey: 'id', title: 'ID', width: 80 },
            { colKey: 'name', title: '等级名称', width: 180 },
            { colKey: 'status', title: '状态', width: 100 },
            { colKey: 'products', title: '适用范围与减免', minWidth: 280, ellipsis: true },
            { colKey: 'op', title: '操作', width: 160 }
          ],
          editVisible: false, toggleVisible: false, editingId: 0, toggleTarget: null,
          form: { name: '', color:'#2374c6', remark:'', status: 1, products: [],group_rules:[] }, formError: '', saving: false, rowKey: 0,
          productGroups:[], selectedGroup:null, groupPercent:10, groupLoading:false, groupError:'',
          memberSeq:0, batchVisible:false, batchPlan:null, batchIds:'', batchSelectedIds:[], batchGradeId:null, batchSaving:false, batchError:'',
          memberGradeId:null,memberIds:[],memberPage:1,membersHasMore:false,membersLoading:false,membersError:'',
          clientId: null, client: null, clientError: '', clientLoading: false,
          clientKeyword: '', clientResults: [], selectedClientSearchId: null,
          clientSearchError: '', clientSearchLoading: false, clientSearchSeq: 0, clientReadSeq: 0,
          selectedGradeId: null, clientSaving: false
        };
      },
      computed: {
        matrixColumns: function () {
          var self=this, editable=this.$checkPermission('auth_six_customer_grade_update');
          return [{colKey:'name',title:'二级商品分组',width:220,fixed:'left'}].concat(this.grades.map(function(grade){
            return {
              colKey:'grade_'+grade.id, title:grade.name+(Number(grade.status)===1?'':'（停用）'), minWidth:150,
              cell:function(h,ctx) {
                var text=self.matrixCell(grade,ctx.row.id);
                if(!editable)return text;
                return h('t-link',{props:{theme:'primary'},on:{click:function(){self.editGroup(grade,ctx.row);}}},[text==='—'?'添加规则':text]);
              }
            };
          }));
        },
        activeGrades: function () { return this.grades.filter(function (g) { return Number(g.status) === 1; }); }
      },
      created: function () { this.loadGrades(); this.loadGroups(); this.loadPolicy(); },
      methods: {
        loadHosts: async function(page) {
          this.hostError='';this.selectedHosts=[];
          if(!Number(this.hostFilter.client_id)){this.hostError='请先输入客户 ID';return;}
          try {var data=this.unwrap(await Axios.get('/customer_grade/renew-hosts',{params:{client_id:Number(this.hostFilter.client_id),product_id:Number(this.hostFilter.product_id)||0,page:page||1}}));
            this.hosts=data.list||[];this.hostTotal=Number(data.count)||0;this.hostPage=page||1;}
          catch(error){this.hostError=this.errorText(error,'实例查询失败');}
        },
        toggleHost: function(id) {id=Number(id);var index=this.selectedHosts.indexOf(id);if(index<0)this.selectedHosts.push(id);else this.selectedHosts.splice(index,1);},
        confirmHosts: function(enable) {if(!this.selectedHosts.length)return;this.hostAction=!!enable;this.hostVisible=true;},
        saveHosts: async function() {if(this.hostSaving)return;this.hostSaving=true;this.hostError='';
          try {await Axios.post('/customer_grade/renew-hosts',{host_ids:this.selectedHosts,enable:this.hostAction?1:0});
            this.hostVisible=false;this.message('success','实例续费设置已更新');await this.loadHosts(this.hostPage);}
          catch(error){this.hostError=this.errorText(error,'实例设置失败');}
          finally{this.hostSaving=false;}
        },
        loadPolicy: async function () {
          try { this.policy=this.unwrap(await Axios.get('/customer_grade/policy')); }
          catch(error){this.policyError=this.errorText(error,'自动等级设置加载失败');}
        },
        savePolicy: async function () {
          if(this.policySaving)return;
          this.policySaving=true;this.policyError='';
          try {this.policy=this.unwrap(await Axios.put('/customer_grade/policy',this.policy));this.message('success','自动等级规则已保存');}
          catch(error){this.policyError=this.errorText(error,'保存失败，请核对等级与金额');}
          finally{this.policySaving=false;}
        },
        message: function (type, text) {
          if (this.$message && typeof this.$message[type] === 'function') this.$message[type](text);
        },
        errorText: function (error, fallback) {
          var body = error && (error.response && error.response.data || error.data);
          return body && typeof body.msg === 'string' && body.msg ? body.msg : fallback;
        },
        searchErrorText: function (error) {
          var body = error && (error.response && error.response.data || error.data);
          var status = Number(error && error.response && error.response.status || body && body.status);
          if (status === 401) return '请重新登录后台后再搜索';
          if (status === 403) return '当前管理员没有查看该列表的权限';
          if (status === 404) return '搜索入口暂不可用，请使用已知 ID';
          return this.errorText(error, '搜索失败，请重试或使用已知 ID');
        },
        unwrap: function (response) {
          var body = response && response.data;
          if (!body || Number(body.status) !== 200) throw { data: body };
          return body.data || {};
        },
        productSummary: function (products) {
          return products.map(function (p) {
            return (p.product_name ? p.product_name+' ' : '') + '#' + p.product_id + ' · 减免 ' + (p.discount_type==='fixed' ? '¥'+Number(p.fixed_discount).toFixed(2) : Number(p.discount_percent).toFixed(2)+'%');
          }).join('；');
        },
        matrixCell:function(grade,id){var rule=(grade.group_rules||[]).find(function(r){return Number(r.group_id)===Number(id);});return rule?(rule.discount_type==='fixed'?'减 ¥'+Number(rule.fixed_discount).toFixed(2):'减 '+Number(rule.discount_percent).toFixed(2)+'%'):'—';},
        editGroup: function (grade, group) {
          this.openEdit(grade);
          var rules=this.form.group_rules, id=Number(group.id);
          var pos=rules.findIndex(function(g){return g.group_id===id;});
          var row=pos<0?this.blankGroup():rules.splice(pos,1)[0];
          row.group_id=id;
          rules.unshift(row);
        },
        viewMember: function (id) {
          if(this.clientSaving)return;
          this.invalidateClientSearch();
          this.clientId=Number(id);
          this.tab='customers';
          this.loadClient();
        },
        loadMembers: async function(page) {
          var ticket=++this.memberSeq, id=Number(this.memberGradeId);
          this.memberIds=[]; this.memberPage=page; this.membersHasMore=false;
          this.membersLoading=false; this.membersError='';
          if(!Number.isSafeInteger(id)||id<1){this.membersError='请先选择等级';return;}
          this.membersLoading=true;
          try {
            var data=this.unwrap(await Axios.get('/customer_grade/grade/'+id+'/members',{params:{page:page}}));
            if(ticket!==this.memberSeq)return;
            this.memberIds=data.ids||[];this.membersHasMore=!!data.has_more;
          }catch(error){
            if(ticket===this.memberSeq)this.membersError=this.errorText(error,'客户列表加载失败');
          }finally{if(ticket===this.memberSeq)this.membersLoading=false;}
        },
        blankGroup:function(){return {key:++this.rowKey,group_id:null,discount_type:'percent',discount_percent:10,fixed_discount:0};},
        loadGroups: async function () {
          try { var data=this.unwrap(await Axios.get('/product/group/second')); this.productGroups=Array.isArray(data.list)?data.list.filter(function(g){return !Number(g.hidden);}):[]; }
          catch(error) { this.groupError=this.searchErrorText(error); }
        },
        addGroupProducts: async function () {
          var id=Number(this.selectedGroup), percent=Number(this.groupPercent);
          if (!Number.isSafeInteger(id)||id<1||!Number.isFinite(percent)||percent<=0||percent>=100) {this.groupError='请选择商品分组与有效减免比例';return;}
          this.groupLoading=true;this.groupError='';
          try {
            var data=this.unwrap(await Axios.get('/product',{params:{id:id,page:1,limit:501}}));
            if (!Array.isArray(data.list)||data.list.length>500||Number(data.count)>500) throw new Error('该分组超过 500 款商品，请缩小范围');
            var old=this.form.products.filter(function(p){return Number(p.product_id)>0;}),seen=new Set(old.map(function(p){return Number(p.product_id);})),fresh=[];
            data.list.forEach(function(p){var pid=Number(p.id);if(Number(p.product_group_id_second)===id&&!Number(p.hidden)&&!Number(p.product_id)&&Number.isSafeInteger(pid)&&pid>0&&!seen.has(pid)){var row=this.blankProduct();row.product_id=pid;row.discount_percent=percent;row.searchKeyword=String(p.name||'');fresh.push(row);seen.add(pid);}},this);
            if (!fresh.length) throw new Error('分组内没有可添加的公开独立商品');
            if (old.length+fresh.length>500) throw new Error('单个等级最多配置 500 款商品');
            this.form.products=old.concat(fresh);
            var added=fresh.length;
            this.message('success','已加入 '+added+' 款商品，保存后才会生效');
          }catch(error){this.groupError=error.message||this.errorText(error,'商品加载失败');}
          finally{this.groupLoading=false;}
        },
        batchApply: async function (revoke) {
          if(this.batchSaving)return;
          var parts=this.batchIds.split(/[,，\s]+/).filter(Boolean), ids=parts.map(Number).concat(this.batchSelectedIds.map(Number)), gradeId=revoke?0:Number(this.batchGradeId);
          if(parts.some(function(v){return !/^[1-9]\d*$/.test(v);})||!ids.length||ids.length>100||ids.some(function(i){return !Number.isSafeInteger(i)||i<1;})||new Set(ids).size!==ids.length||(!revoke&&!this.activeGrades.some(function(g){return Number(g.id)===gradeId;}))){this.batchError='请填写 1 至 100 个不重复客户编号，并选择有效等级';return;}
          if(!revoke && this.competingProvider){this.batchError='请先停用其他等级折扣插件';return;}
          this.batchError='';
          this.batchPlan={ids:ids,gradeId:gradeId,action:revoke?'撤销等级':'授予「'+this.activeGrades.find(function(g){return Number(g.id)===gradeId;}).name+'」'};
          this.batchVisible=true;
        },
        submitBatch: async function () {
          if(this.batchSaving || !this.batchVisible || !this.batchPlan)return;
          var ids=this.batchPlan.ids, gradeId=this.batchPlan.gradeId;
          this.batchSaving=true;this.batchError='';
          try{var result=this.unwrap(await Axios.post('/customer_grade/client/batch',{client_ids:ids,grade_id:gradeId}));this.message('success','已处理 '+result.count+' 位客户');this.batchIds='';this.batchSelectedIds=[];if(this.memberGradeId)await this.loadMembers(1);if(this.client)await this.loadClient();}
          catch(error){this.batchError=this.errorText(error,'批量操作失败');}
          finally{this.batchSaving=false;this.batchVisible=false;this.batchPlan=null;}
        },
        loadGrades: async function () {
          this.loading = true; this.gradeError = '';
          try {
            var data = this.unwrap(await Axios.get('/customer_grade/grade'));
            if (!Array.isArray(data.list)) throw new Error('等级列表格式不正确');
            this.grades = data.list;
            this.competingProvider = String(data.competing_provider || '');
          } catch (error) {
            this.gradeError = this.errorText(error, error.message || '等级加载失败，请重试');
          } finally { this.loading = false; }
        },
        previewDiscount:function(p){return Math.min(100,p.discount_type==='fixed'?Number(p.fixed_discount||0):Number(p.discount_percent||0)).toFixed(2);},
        blankProduct: function () { return { key: ++this.rowKey, product_id: null, discount_percent: null,discount_type:'percent',fixed_discount:0,
          searchKeyword: '', searchResults: [], selectedSearchId: null, searchError: '', searchLoading: false, searchSeq: 0 }; },
        openCreate: function () {
          this.editingId = 0; this.form = { name: '', color:'#2374c6', remark:'', status: 1, products: [this.blankProduct()],group_rules:[] };
          this.formError = ''; this.editVisible = true;
        },
        openEdit: function (grade) {
          this.editingId = Number(grade.id);
          this.form = { name: String(grade.name || ''), color:String(grade.color||'#2374c6'), remark:String(grade.remark||''), status: Number(grade.status),
            group_rules:(grade.group_rules||[]).map(function(g){return {key:++this.rowKey,group_id:Number(g.group_id),discount_type:g.discount_type||'percent',discount_percent:Number(g.discount_percent),fixed_discount:Number(g.fixed_discount)};},this),
            products: (grade.products || []).map(function (p) {
              return { key: ++this.rowKey, product_id: Number(p.product_id), discount_percent: Number(p.discount_percent),discount_type:p.discount_type||'percent',fixed_discount:Number(p.fixed_discount||0),
                searchKeyword: String(p.product_name||''), searchResults: [], selectedSearchId: null, searchError: '', searchLoading: false, searchSeq: 0 };
            }, this) };
          this.formError = ''; this.editVisible = true;
        },
        addProduct: function () { this.form.products.push(this.blankProduct()); },
        removeProduct: function (index) { this.form.products.splice(index, 1); },
        invalidateProductSearch: function (row) {
          row.searchSeq++; row.searchResults = []; row.selectedSearchId = null;
          row.searchError = ''; row.searchLoading = false;
        },
        searchProducts: async function (row) {
          var keyword = String(row.searchKeyword || '').trim();
          if (!keyword) { this.invalidateProductSearch(row); return; }
          var ticket = ++row.searchSeq; row.searchLoading = true; row.searchError = '';
          row.searchResults = []; row.selectedSearchId = null;
          try {
            var data = this.unwrap(await Axios.get('/product', { params: { keywords: keyword, page: 1, limit: 20 } }));
            if (ticket !== row.searchSeq || keyword !== String(row.searchKeyword || '').trim()) return;
            if (!Array.isArray(data.list)) throw new Error('商品列表格式不正确');
            row.searchResults = data.list.slice(0, 20).filter(function (item) {
              return Number.isSafeInteger(Number(item.id)) && Number(item.id) > 0;
            }).map(function (item) {
              var name = String(item.name || item.product_name || '商品').slice(0, 80);
              return { id: Number(item.id), label: name + ' · #' + item.id };
            });
            if (!row.searchResults.length) row.searchError = '没有匹配的商品，请核对关键词或使用已知商品 ID';
          } catch (error) {
            if (ticket === row.searchSeq) row.searchError = this.searchErrorText(error);
          } finally { if (ticket === row.searchSeq) row.searchLoading = false; }
        },
        chooseProduct: function (row, value) {
          var id = Number(value == null ? row.selectedSearchId : value);
          if (row.searchResults.some(function (item) { return item.id === id; })) row.product_id = id;
        },
        validatedProducts: function (rows) {
          var seen = {};
          return rows.map(function (row) {
            var id = Number(row.product_id), text = String(row.discount_percent), percent = Number(text);
            if (!Number.isSafeInteger(id) || id <= 0) throw new Error('请填写有效的商品 ID');
            var kind=row.discount_type||'percent',fixed=String(row.fixed_discount),value=Number(fixed);
            if(kind==='percent'&&(!/^[0-9]+(?:\.[0-9]{1,2})?$/.test(text)||!Number.isFinite(percent)||percent<=0||percent>=100))throw new Error('减免比例须大于 0%、小于 100%，且最多两位小数');
            if(kind==='fixed'&&(!/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/.test(fixed)||!Number.isFinite(value)||value<=0))throw new Error('固定减免金额须大于零，且最多两位小数');
            if (seen[id]) throw new Error('同一商品只能填写一次');
            seen[id] = true;
            return { product_id: id, discount_percent: kind==='fixed'?0:Number(percent.toFixed(2)),discount_type:kind,fixed_discount:kind==='fixed'?Number(value.toFixed(2)):0 };
          });
        },
        saveGrade: async function () {
          if (this.saving) return;
          var payload;
          try {
            var name = this.form.name.trim();
            if (!name || name.length > 80) throw new Error('请输入 1 至 80 字的等级名称');
            if(!/^#[0-9a-fA-F]{6}$/.test(this.form.color)||this.form.remark.length>200)throw new Error('代表色须为六位十六进制颜色，备注最多 200 字');
            var groupIds=new Set(),rules=this.form.group_rules.map(function(g){var id=Number(g.group_id),kind=g.discount_type||'percent',pct=Number(g.discount_percent),fixed=Number(g.fixed_discount);if(!Number.isSafeInteger(id)||id<1||groupIds.has(id)||!this.productGroups.some(function(item){return Number(item.id)===id;})||(kind==='percent'&&(!Number.isFinite(pct)||pct<=0||pct>=100))||(kind==='fixed'&&(!Number.isFinite(fixed)||fixed<=0)))throw new Error('请核对分组、折扣数值并移除重复规则');groupIds.add(id);return {group_id:id,discount_type:kind,discount_percent:kind==='percent'?pct:0,fixed_discount:kind==='fixed'?fixed:0};},this);
            payload = { name: name, color:this.form.color, remark:this.form.remark, status: Number(this.form.status), products: this.validatedProducts(this.form.products.filter(function(p){
              return p.product_id!=null || p.discount_percent!=null || p.fixed_discount || p.searchKeyword;
            })),group_rules:rules };
            if (payload.status !== 0 && payload.status !== 1) throw new Error('请选择等级状态');
          } catch (error) { this.formError = error.message; return; }
          this.saving = true; this.formError = '';
          try {
            if (this.editingId) this.unwrap(await Axios.put('/customer_grade/grade/' + this.editingId, payload));
            else this.unwrap(await Axios.post('/customer_grade/grade', payload));
            this.editVisible = false; this.message('success', '等级已保存'); await this.loadGrades();
          } catch (error) { this.formError = this.errorText(error, '保存失败，请重试'); }
          finally { this.saving = false; }
        },
        confirmToggle: function (grade) { this.toggleTarget = grade; this.formError = ''; this.toggleVisible = true; },
        saveToggle: async function () {
          if (this.saving || !this.toggleTarget) return;
          var grade = this.toggleTarget;
          var payload = { status: Number(grade.status) === 1 ? 0 : 1 };
          this.saving = true; this.formError = '';
          try {
            this.unwrap(await Axios.put('/customer_grade/grade/' + Number(grade.id), payload));
            this.toggleVisible = false; this.message('success', payload.status ? '等级已启用' : '等级已停用');
            await this.loadGrades();
          } catch (error) { this.formError = this.errorText(error, '状态更新失败，请重试'); }
          finally { this.saving = false; }
        },
        validClientId: function () {
          var id = Number(this.clientId);
          if (!Number.isSafeInteger(id) || id <= 0) throw new Error('请输入有效的客户 ID');
          return id;
        },
        invalidateClient: function () {
          this.clientReadSeq++;
          this.client = null; this.selectedGradeId = null;
          this.clientLoading = false; this.clientError = '';
        },
        invalidateClientSearch: function () {
          this.clientSearchSeq++; this.clientResults = []; this.selectedClientSearchId = null;
          this.clientSearchError = ''; this.clientSearchLoading = false;
        },
        searchClients: async function () {
          var keyword = String(this.clientKeyword || '').trim();
          if (!keyword) { this.invalidateClientSearch(); return; }
          var ticket = ++this.clientSearchSeq;
          this.clientSearchLoading = true; this.clientSearchError = '';
          this.clientResults = []; this.selectedClientSearchId = null;
          try {
            var data = this.unwrap(await Axios.get('/client', { params: { keywords: keyword, page: 1, limit: 20 } }));
            if (ticket !== this.clientSearchSeq || keyword !== String(this.clientKeyword || '').trim()) return;
            if (!Array.isArray(data.list)) throw new Error('客户列表格式不正确');
            this.clientResults = data.list.slice(0, 20).filter(function (item) {
              return Number.isSafeInteger(Number(item.id)) && Number(item.id) > 0;
            }).map(function (item) {
              var name = String(item.name || item.username || '客户').slice(0, 80);
              return { id: Number(item.id), label: name + ' · #' + item.id };
            });
            if (!this.clientResults.length) this.clientSearchError = '没有匹配的客户，请核对关键词或使用已知客户 ID';
          } catch (error) {
            if (ticket === this.clientSearchSeq) this.clientSearchError = this.searchErrorText(error);
          } finally { if (ticket === this.clientSearchSeq) this.clientSearchLoading = false; }
        },
        chooseClient: async function (value) {
          var id = Number(value == null ? this.selectedClientSearchId : value);
          if (!this.clientResults.some(function (item) { return item.id === id; })) return;
          this.clientId = id;
          await this.loadClient();
        },
        loadClient: async function () {
          var id;
          try { id = this.validClientId(); } catch (error) { this.invalidateClient(); this.clientError = error.message; return false; }
          var ticket = ++this.clientReadSeq;
          this.clientLoading = true; this.clientError = ''; this.client = null;
          try {
            var data = this.unwrap(await Axios.get('/customer_grade/client/' + id));
            if (ticket !== this.clientReadSeq || Number(this.clientId) !== id) return false;
            if (Number(data.client_id) !== id) throw new Error('客户回读不匹配');
            this.client = data; this.selectedGradeId = Number(data.grade_id) || null;
            return true;
          } catch (error) { if (ticket === this.clientReadSeq) this.clientError = this.errorText(error, error.message || '客户查询失败，请重试'); return false; }
          finally { if (ticket === this.clientReadSeq) this.clientLoading = false; }
        },
        confirmClientGrade: async function (expected, text) {
          if (!await this.loadClient()) return;
          if (Number(this.client.grade_id) !== expected) {
            this.clientError = '当前等级与提交结果不一致，请核对后再操作';
            return;
          }
          this.message('success', text);
        },
        assignClient: async function () {
          if (this.clientSaving || this.clientLoading || !this.client) return;
          if (this.competingProvider) {
            this.clientError = '请先停用另一等级插件，再刷新本页并核对报价后分配';
            return;
          }
          var id = Number(this.client.client_id);
          if (Number(this.clientId) !== id) { this.invalidateClient(); this.clientError = '客户 ID 已改变，请重新查询'; return; }
          var gradeId = Number(this.selectedGradeId);
          if (!this.activeGrades.some(function (g) { return Number(g.id) === gradeId; })) {
            this.clientError = '请选择使用中的等级'; return;
          }
          this.clientSaving = true; this.clientError = '';
          try {
            this.unwrap(await Axios.put('/customer_grade/client/' + id, { grade_id: gradeId }));
            if (Number(this.clientId) !== id) { this.invalidateClient(); this.clientError = '客户 ID 已改变，请重新查询并核对原客户操作'; return; }
            await this.confirmClientGrade(gradeId, '已授予客户等级');
          } catch (error) { this.clientError = this.errorText(error, '授予失败，请重试'); }
          finally { this.clientSaving = false; }
        },
        revokeClient: async function () {
          if (this.clientSaving || this.clientLoading || !this.client || !this.client.grade_id) return;
          var id = Number(this.client.client_id);
          if (Number(this.clientId) !== id) { this.invalidateClient(); this.clientError = '客户 ID 已改变，请重新查询'; return; }
          this.clientSaving = true; this.clientError = '';
          try {
            this.unwrap(await Axios.delete('/customer_grade/client/' + id));
            if (Number(this.clientId) !== id) { this.invalidateClient(); this.clientError = '客户 ID 已改变，请重新查询并核对原客户操作'; return; }
            await this.confirmClientGrade(0, '已撤销客户等级');
          } catch (error) { this.clientError = this.errorText(error, '撤销失败，请重试'); }
          finally { this.clientSaving = false; }
        }
      }
    }).$mount(element);
    if (typeof previousOnload === 'function') previousOnload();
  };
})(window);
