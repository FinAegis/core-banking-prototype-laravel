import { AxiosInstance } from 'axios';
import { 
  Account, 
  CreateAccountParams, 
  ApiResponse, 
  PaginatedResponse,
  ListParams,
  RequestOptions,
  Amount
} from '../types';
import { idempotencyConfig } from '../idempotency';

export class Accounts {
  constructor(private client: AxiosInstance) {}

  /**
   * List all accounts
   */
  async list(params?: ListParams): Promise<PaginatedResponse<Account>> {
    const response = await this.client.get('/accounts', { params });
    return response.data;
  }

  /**
   * Create a new account
   */
  async create(data: CreateAccountParams): Promise<ApiResponse<Account>> {
    const response = await this.client.post('/accounts', data);
    return response.data;
  }

  /**
   * Get account details
   */
  async get(uuid: string): Promise<ApiResponse<Account>> {
    const response = await this.client.get(`/accounts/${uuid}`);
    return response.data;
  }

  /**
   * Delete an account
   */
  async delete(uuid: string): Promise<ApiResponse<{ message: string }>> {
    const response = await this.client.delete(`/accounts/${uuid}`);
    return response.data;
  }

  /**
   * Freeze an account
   */
  async freeze(uuid: string, reason: string, authorizedBy?: string): Promise<ApiResponse<{ message: string }>> {
    const response = await this.client.post(`/accounts/${uuid}/freeze`, {
      reason,
      authorized_by: authorizedBy
    });
    return response.data;
  }

  /**
   * Unfreeze an account
   */
  async unfreeze(uuid: string, reason: string, authorizedBy?: string): Promise<ApiResponse<{ message: string }>> {
    const response = await this.client.post(`/accounts/${uuid}/unfreeze`, {
      reason,
      authorized_by: authorizedBy
    });
    return response.data;
  }

  /**
   * Get account balances
   */
  async getBalances(uuid: string): Promise<ApiResponse<{
    account_uuid: string;
    balances: Array<{
      asset_code: string;
      /** The balance in minor units of the asset, for example cents. */
      balance: number;
      /** The balance formatted in major units, for example "25.50". */
      formatted: string;
      asset: {
        code: string;
        name: string;
        type: string;
        symbol: string;
        precision: number;
      };
    }>;
    summary: {
      total_assets: number;
      total_usd_equivalent: string;
    };
  }>> {
    const response = await this.client.get(`/accounts/${uuid}/balances`);
    return response.data;
  }

  /**
   * Deposit funds to an account. A retry carries the same Idempotency-Key.
   * The amount is in major units of the asset, for example '100.00' for 100
   * US dollars, not cents. A decimal string keeps every digit exact.
   */
  async deposit(uuid: string, amount: Amount, assetCode: string = 'USD', options?: RequestOptions): Promise<ApiResponse<Transaction>> {
    const response = await this.client.post(`/accounts/${uuid}/deposit`, {
      amount,
      asset_code: assetCode
    }, idempotencyConfig(options));
    return response.data;
  }

  /**
   * Withdraw funds from an account. A retry carries the same Idempotency-Key.
   * The amount is in major units of the asset, for example '50.00' for 50 US
   * dollars, not cents. A decimal string keeps every digit exact.
   */
  async withdraw(uuid: string, amount: Amount, assetCode: string = 'USD', options?: RequestOptions): Promise<ApiResponse<Transaction>> {
    const response = await this.client.post(`/accounts/${uuid}/withdraw`, {
      amount,
      asset_code: assetCode
    }, idempotencyConfig(options));
    return response.data;
  }

  /**
   * Get account transaction history
   */
  async getTransactions(uuid: string, params?: ListParams): Promise<PaginatedResponse<Transaction>> {
    const response = await this.client.get(`/accounts/${uuid}/transactions`, { params });
    return response.data;
  }

  /**
   * Get account transfer history
   */
  async getTransfers(uuid: string, params?: ListParams): Promise<PaginatedResponse<Transfer>> {
    const response = await this.client.get(`/accounts/${uuid}/transfers`, { params });
    return response.data;
  }
}

// Import types used in this file
import { Transaction, Transfer } from '../types';