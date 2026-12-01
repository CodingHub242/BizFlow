import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable } from 'rxjs';
import { API_URL } from '../config/api.config';

export interface EngageContact {
  id: number;
  customer_id: number | null;
  name: string | null;
  phone: string | null;
  normalized_phone: string | null;
  email: string | null;
  company_name: string | null;
  source: string;
  lifecycle_status: EngageLifecycleStatus;
  status: EngageContactStatus;
  notes: string | null;
  customer?: {
    id: number;
    name: string;
    phone: string | null;
    email: string | null;
  } | null;

  created_at: string | null;
}

export interface EngageAssignee {
  id: number;
  name: string;
}

export interface EngageMessage {
  id: number;
  conversation_id: number;
  provider_message_id: string | null;
  direction: 'inbound' | 'outbound';
  message_type: string;
  body: string | null;
  status: string;
  media: unknown[] | null;
  metadata: Record<string, unknown> | null;
  sent_at: string | null;
  delivered_at: string | null;
  read_at: string | null;
  created_at: string;
  updated_at: string;
  received_at?: string | null;
}

export interface EngageConversation {
  id: number;
  contact_id: number;
  channel: string;
  external_conversation_id: string | null;
  status: 'open' | 'closed' | 'pending';
  assigned_to: number | null;
  unread_count: number;
  last_message_at: string | null;
  last_inbound_at: string | null;
  contact?: EngageContact | null;
  assignee?: EngageAssignee | null;
  latest_message?: EngageMessage | null;
  messages_count?: number;
  created_at: string;
  updated_at: string;

  last_page?: number;
  current_page?: number;

  customerId:number | null;

  handling_mode: 'ai' | 'human';
  handling_version: number;
  handling_changed_at: string | null;
}

export interface ApiResponse<T> {
  success: boolean;
  data: T;
  message?: string;
}

export interface PaginatedResponse<T> {
  data: T[];

  links: {
    first: string | null;
    last: string | null;
    prev: string | null;
    next: string | null;
  };

  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
  };

  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  from: number | null;
  to: number | null;
}

export interface EngageMessageResponse {
  message: string;
  data: EngageMessage;
}

export interface ConversationFilters {
  search?: string;
  status?: 'open' | 'closed' | 'pending';
  channel?: string;
  assigned_to?: number;
  per_page?: number;
  page?: number;
}

export interface EngageWhatsAppNumber {
  id: number;
  whatsapp_account_id: number;
  phone_number_id: string;
  display_phone_number: string | null;
  verified_name: string | null;
  quality_rating: string | null;
  messaging_limit_tier: string | null;
  is_default: boolean;
  status: 'active' | 'inactive';
 

  // Coexistence details
  onboarding_mode?: 'standard' | 'coexistence' | null;
  signup_event?: string | null;
  is_on_biz_app?: boolean | null;
  platform_type?: string | null;

  created_at: string;
  updated_at: string;
}

export interface EngageWhatsAppAccount {
  id: number;
  tenant_id: number;
  business_id: string | null;
  waba_id: string;
  name: string | null;
  token_expires_at: string | null;
  status: 'active' | 'inactive';
  connected_by: number | null;
  numbers?: EngageWhatsAppNumber[];
  created_at: string;
  updated_at: string;

  current_page?: number | null;
}

export interface EngageWhatsAppNumberResponse {
  message: string;
  data: EngageWhatsAppNumber;
}

export interface EngageWhatsAppAccountResponse {
  message?: string;
  data: EngageWhatsAppAccount;
}

export interface EngageEmployee {
  id: number;
  user_id: number | null;
  name: string | null;
  email: string | null;
  job_title: string | null;
  employment_status: 'active' | 'inactive' | 'suspended';
  branch_name?: string | null;
}

export interface EngageEmployeeListResponse {
  success: boolean;
  data: EngageEmployee[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}


export interface EngageContactFilters {
  search?: string;
  status?: 'active' | 'inactive' | 'archived';
  lifecycle_status?: 'prospect' | 'lead' | 'customer';
  source?: string;
  per_page?: number;
  page?: number;
}

export interface EngageContactListResponse {
  success: boolean;
  data: EngageContact[];
  meta: {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
  };
}

export interface EngageContactResponse {
  success: boolean;
  message?: string;
  warning?: string | null;
  data: EngageContact;
}

export interface UpdateEngageContactPayload {
  name?: string | null;
  phone?: string | null;
  email?: string | null;
  company_name?: string | null;
  source?: string;
  lifecycle_status?: EngageLifecycleStatus;
  status?: EngageContactStatus;
  notes?: string | null;
}


export interface CoreCustomer {
  id: number;
  name: string;
  phone: string | null;
  email: string | null;
}

export interface CoreCustomerListResponse {
  success: boolean;
  data: CoreCustomer[];
  meta: {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
  };
}

export interface ConvertProspectPayload {
  name: string;
  email?: string | null;
  phone?: string | null;
  company_name?: string | null;
  address?: string | null;
  city?: string | null;
  country?: string | null;
  notes?: string | null;
}

export interface ConvertProspectResponse {
  success: boolean;
  message: string;
  data?: {
    contact: EngageContact;
    customer: CoreCustomer;
  };
  customer?: CoreCustomer;
  matching_customers?: CoreCustomer[];
}

export interface CreateEngageContactPayload {
  name: string;
  phone?: string | null;
  email?: string | null;
  company_name?: string | null;
  source: string;
  lifecycle_status: 'prospect' | 'lead';
  notes?: string | null;
}

export interface CustomerOrderItem {
  id: number;
  catalog_item_id: number;
  quantity: string;
  unit_price: string;
  line_total: string;
  catalog_item?: {
    id: number;
    name: string;
    sku: string | null;
    type: string;
  } | null;
}

export interface CustomerOrder {
  id: number;
  customer_id: number | null;
  order_number: string;
  status: string;
  payment_status: string;
  subtotal: string;
  discount: string;
  tax: string;
  total: string;
  created_at: string;
  items: CustomerOrderItem[];
}

export interface CustomerOrdersResponse {
  current_page: number;
  data: CustomerOrder[];
  last_page: number;
  per_page: number;
  total: number;
}

export interface CustomerInvoiceItem {
  id: number;
  catalog_item_id: number | null;
  name: string;
  quantity: string;
  unit_price: string;
  discount: string;
  tax: string;
  line_total: string;
}

export interface CustomerInvoice {
  id: number;
  invoice_number: string;
  status: string;
  payment_status: string;
  subtotal: string;
  discount: string;
  tax: string;
  total: string;
  issued_at: string | null;
  due_at: string | null;
  notes: string | null;
  customer_id: number;
  branch_id: number;
  order_id: number | null;
  items: CustomerInvoiceItem[];
  customer: {
    id: number;
    name: string;
    company_name: string | null;
  } | null;
  branch: {
    id: number;
    name: string;
    code: string | null;
  } | null;
  net_paid: number;
  credit_applied: number;
  payments: unknown[];
  balance_due: number;
  created_at: string;
  updated_at: string;
}

export interface CustomerInvoicesResponse {
  success: boolean;
  data: CustomerInvoice[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
  };
  links: {
    first: string | null;
    last: string | null;
    prev: string | null;
    next: string | null;
  };
  summary: {
    matching_invoice_count: number;
    matching_invoice_total: number;
    outstanding_invoice_total: number;
  };
}

export type InvoicePaymentMethod =
  | 'cash'
  | 'mobile_money'
  | 'bank_transfer'
  | 'card'
  | 'cheque'
  | 'other';

export interface RecordInvoicePaymentPayload {
  amount: number;
  method: InvoicePaymentMethod;
  reference?: string | null;
  notes?: string | null;
  paid_at?: string;
}

export interface RecordInvoicePaymentResponse {
  success: boolean;
  message: string;
  data: {
    id: number;
    invoice_id: number;
    amount: string | number;
    method: InvoicePaymentMethod;
    reference?: string | null;
    notes?: string | null;
    paid_at: string;
  };
}

export interface BeezBudSettings {
  feature: 'beezbud';
  is_enabled: boolean;
}

export interface BeezBudSettingsResponse {
  success: boolean;
  data: BeezBudSettings;
  message?: string;
}

export interface ConnectWhatsAppPayload {
  code: string;
  waba_id: string;
  phone_number_id: string;
  business_id?: string | null;
  onboarding_mode: 'standard' | 'coexistence';
  signup_event: string;
}

export interface WhatsAppHistorySyncResult {
  status: 'requesting' | 'requested' | 'processing' | 'completed' |
          'failed' | 'unknown' | string;
  request_id: string | null;
  already_attempted: boolean;
  error?: string | null;
}


export type EngageLifecycleStatus = 'prospect' | 'lead' | 'customer';

export type EngageContactStatus = 'active' | 'inactive' | 'archived';

@Injectable({
  providedIn: 'root',
})
export class EngageService {
  private readonly http = inject(HttpClient);
  private readonly apiUrl = `${API_URL}/engage`;

  getConversations(
  filters: ConversationFilters = {}
): Observable<PaginatedResponse<EngageConversation>> {
  let params = new HttpParams();

  Object.entries(filters).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== '') {
      params = params.set(key, String(value));
    }
  });

  return this.http.get<PaginatedResponse<EngageConversation>>(
    `${this.apiUrl}/conversations`,
    { params }
  );
}

  getConversation(id: number): Observable<{ data: EngageConversation }> {
    return this.http.get<{ data: EngageConversation }>(
      `${this.apiUrl}/conversations/${id}`
    );
  }

 getMessages(
  conversationId: number,
  page = 1,
  perPage = 50
): Observable<PaginatedResponse<EngageMessage>> {
  const params = new HttpParams()
    .set('page', page)
    .set('per_page', perPage);

  return this.http.get<PaginatedResponse<EngageMessage>>(
    `${this.apiUrl}/conversations/${conversationId}/messages`,
    { params }
  );
}

createContact(
  payload: CreateEngageContactPayload
): Observable<EngageContactResponse> {
  return this.http.post<EngageContactResponse>(
    `${this.apiUrl}/contacts`,
    payload
  );
}

  markAsRead(
    conversationId: number
  ): Observable<{ data: EngageConversation }> {
    return this.http.post<{ data: EngageConversation }>(
      `${this.apiUrl}/conversations/${conversationId}/read`,
      {}
    );
  }

  sendMessage(
    conversationId: number,
    body: string
  ): Observable<EngageMessageResponse> {
    return this.http.post<EngageMessageResponse>(
      `${this.apiUrl}/conversations/${conversationId}/messages`,
      { body }
    );
  }

  // WhatsApp account management

getWhatsAppAccounts(
  page = 1,
  perPage = 20
): Observable<ApiResponse<PaginatedResponse<EngageWhatsAppAccount>>> {
  const params = new HttpParams()
    .set('page', page)
    .set('per_page', perPage);

  return this.http.get<ApiResponse<PaginatedResponse<EngageWhatsAppAccount>>>(
    `${this.apiUrl}/whatsapp/accounts`,
    { params }
  );
}

getWhatsAppAccount(
  accountId: number
): Observable<ApiResponse<EngageWhatsAppAccount>> {
  return this.http.get<ApiResponse<EngageWhatsAppAccount>>(
    `${this.apiUrl}/whatsapp/accounts/${accountId}`
  );
}

getWhatsAppNumbers(
  page = 1,
  perPage = 20
): Observable<ApiResponse<PaginatedResponse<EngageWhatsAppNumber>>> {
  const params = new HttpParams()
    .set('page', page)
    .set('per_page', perPage);

  return this.http.get<ApiResponse<PaginatedResponse<EngageWhatsAppNumber>>>(
    `${this.apiUrl}/whatsapp/numbers`,
    { params }
  );
}

setDefaultWhatsAppNumber(
  numberId: number
): Observable<ApiResponse<EngageWhatsAppNumber>> {
  return this.http.post<ApiResponse<EngageWhatsAppNumber>>(
    `${this.apiUrl}/whatsapp/numbers/${numberId}/default`,
    {}
  );
}


getCoreCustomers(
  search: string,
  page = 1,
  perPage = 10
): Observable<CoreCustomerListResponse> {
  const params = new HttpParams()
    .set('search', search)
    .set('page', page)
    .set('per_page', perPage);

  return this.http.get<CoreCustomerListResponse>(
    `${API_URL}/customers`,
    { params }
  );
}


updateWhatsAppAccountStatus(
  accountId: number,
  status: 'active' | 'inactive'
): Observable<ApiResponse<EngageWhatsAppAccount>> {
  return this.http.patch<ApiResponse<EngageWhatsAppAccount>>(
    `${this.apiUrl}/whatsapp/accounts/${accountId}/status`,
    { status }
  );
}

updateWhatsAppNumberStatus(
  numberId: number,
  status: 'active' | 'inactive'
): Observable<ApiResponse<EngageWhatsAppNumber>> {
  return this.http.patch<ApiResponse<EngageWhatsAppNumber>>(
    `${this.apiUrl}/whatsapp/numbers/${numberId}/status`,
    { status }
  );
}

getEmployees(
  page = 1
): Observable<EngageEmployeeListResponse> {
  const params = new HttpParams().set('page', page);

  return this.http.get<EngageEmployeeListResponse>(
    `${API_URL}/employees`,
    { params }
  );
}

assignConversation(
  conversationId: number,
  assignedTo: number | null
): Observable<{ data: EngageConversation }> {
  return this.http.patch<{ data: EngageConversation }>(
    `${this.apiUrl}/conversations/${conversationId}/assignment`,
    { assigned_to: assignedTo }
  );
}

updateConversationStatus(
  conversationId: number,
  status: 'open' | 'closed'
): Observable<{ data: EngageConversation }> {
  return this.http.patch<{ data: EngageConversation }>(
    `${this.apiUrl}/conversations/${conversationId}/status`,
    { status }
  );
}


  // Engage Contacts

  getContacts(
    filters: EngageContactFilters = {}
  ): Observable<EngageContactListResponse> {
    let params = new HttpParams();

    Object.entries(filters).forEach(([key, value]) => {
      if (value !== undefined && value !== null && value !== '') {
        params = params.set(key, String(value));
      }
    });

    return this.http.get<EngageContactListResponse>(
      `${this.apiUrl}/contacts`,
      { params }
    );
  }

  getContact(
    contactId: number
  ): Observable<EngageContactResponse> {
    return this.http.get<EngageContactResponse>(
      `${this.apiUrl}/contacts/${contactId}`
    );
  }

  updateContact(
    contactId: number,
    payload: UpdateEngageContactPayload
  ): Observable<EngageContactResponse> {
     const url = `${this.apiUrl}/contacts/${contactId}`;

  //console.log('CONTACT UPDATE URL:', url);
  //console.log('CONTACT UPDATE METHOD: PUT');

  return this.http.put<EngageContactResponse>(url, payload);
  }


linkContactToCustomer(
  contactId: number,
  customerId: number
): Observable<EngageContactResponse> {
  return this.http.patch<EngageContactResponse>(
    `${this.apiUrl}/contacts/${contactId}/link-customer`,
    { customer_id: customerId }
  );
}

convertProspectToCustomer(
  contactId: number,
  payload: ConvertProspectPayload
): Observable<ConvertProspectResponse> {
  return this.http.post<ConvertProspectResponse>(
    `${this.apiUrl}/contacts/${contactId}/convert`,
    payload
  );
}

getCustomerInvoices(
  customerId: number,
  page = 1,
  perPage = 10
): Observable<CustomerInvoicesResponse> {
  const params = new HttpParams()
    .set('customer_id', customerId)
    .set('page', page)
    .set('per_page', perPage);

  return this.http.get<CustomerInvoicesResponse>(
    `${API_URL}/invoices`,
    { params }
  );
}

getCustomerOrders(
  customerId: number,
  page = 1,
  perPage = 10
): Observable<CustomerOrdersResponse> {
  const params = new HttpParams()
    .set('customer_id', customerId)
    .set('page', page)
    .set('per_page', perPage);

  return this.http.get<CustomerOrdersResponse>(
    `${API_URL}/sales`,
    { params }
  );
}


recordInvoicePayment(
  invoiceId: number,
  payload: RecordInvoicePaymentPayload
): Observable<RecordInvoicePaymentResponse> {
  return this.http.post<RecordInvoicePaymentResponse>(
    `${API_URL}/invoices/${invoiceId}/payments`,
    payload
  );
}

getBeezBudSettings(): Observable<BeezBudSettingsResponse> {
  return this.http.get<BeezBudSettingsResponse>(
    `${this.apiUrl}/settings/beezbud`
  );
}

updateBeezBudSettings(
  isEnabled: boolean
): Observable<BeezBudSettingsResponse> {
  return this.http.patch<BeezBudSettingsResponse>(
    `${this.apiUrl}/settings/beezbud`,
    { is_enabled: isEnabled }
  );
}

takeOverConversation(
  conversationId: number
): Observable<{ data: EngageConversation }> {
  return this.http.post<{ data: EngageConversation }>(
    `${this.apiUrl}/conversations/${conversationId}/takeover`,
    {}
  );
}

handBackToBeezBud(
  conversationId: number
): Observable<{ data: EngageConversation }> {
  return this.http.post<{ data: EngageConversation }>(
    `${this.apiUrl}/conversations/${conversationId}/hand-back`,
    {}
  );
}


connectWhatsApp(
  payload: ConnectWhatsAppPayload
): Observable<EngageWhatsAppAccountResponse> {
  return this.http.post<EngageWhatsAppAccountResponse>(
    `${this.apiUrl}/whatsapp/accounts`,
    payload
  );
}

requestWhatsAppHistorySync(
  numberId: number
): Observable<ApiResponse<WhatsAppHistorySyncResult>> {
  return this.http.post<ApiResponse<WhatsAppHistorySyncResult>>(
    `${this.apiUrl}/whatsapp/numbers/${numberId}/sync-history`,
    {}
  );
}

}