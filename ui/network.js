import { ZeroAddress, SigningKey, Transaction, computeAddress, getAddress, parseUnits, randomBytes, toQuantity } from 'ethers'

const endpoint = 'https://rpc-test.stapleport.com'
const faucet = 'https://faucet.stapleport.com/v1/claim'
const hub = '0xC8E7104416d30Bd58782D373EC59B4D4066fc8f1'
export const assert = ok => { if (!ok) throw Error('Verification failed') }
export const validHash = hash => typeof hash === 'string' && /^0x[\da-f]{64}$/i.test(hash)
export const isTest = a => a.chainId === 78756 && a.token === ZeroAddress && a.symbol === 'USDSP'
export const explorer = a => 'https://blockscan-test.stapleport.com'
export function validate(a) {
  assert(isTest(a))
  assert(getAddress(a.address) !== ZeroAddress && a.address !== a.token && a.address !== hub)
  assert(/^\d{1,15}\.\d{2}$/.test(a.amount) && parseUnits(a.amount) > 0n && Number.isSafeInteger(a.expiresAt))
  return a
}
export async function request(url, data) {
  const r = await fetch(url, { credentials:'same-origin', headers:data?{}:{'X-Stapleport-Status':location.hash.slice(1)}, referrerPolicy:'no-referrer', cache:'no-store',
    redirect:'error', signal:AbortSignal.timeout(18000),
    ...(data ? {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(data)} : {}) })
  assert(r.ok)
  return r.json()
}
async function rpc(method, ...params) {
  const res = await request(endpoint,{jsonrpc:'2.0',id:1,method,params})
  assert(res.id === 1 && !res.error && res.result !== undefined)
  return res.result
}
async function chain() {
  assert(await rpc('eth_chainId') === '0x133a4')
}
export async function claim(a, address) {
  assert(isTest(a) && getAddress(address) !== ZeroAddress && getAddress(address) !== getAddress(a.address))
  const r = await request(faucet,{chainId:78756,asset:ZeroAddress,target:getAddress(address)})
  assert(validHash(r.txHash))
  return r.txHash
}
export async function automatic(a, preflight, mark) {
  validate(a)
  assert(isTest(a))
  const value = parseUnits(a.amount)
  assert(value < parseUnits('100'))
  await chain()
  const key = new SigningKey(randomBytes(32))
  const from = computeAddress(key.publicKey)
  const hash = await claim(a,from)
  for (let i=0;i<30;i++) {
    const receipt = await rpc('eth_getTransactionReceipt',hash)
    if (receipt) {
      assert(receipt.status === '0x1' && receipt.transactionHash === hash)
      break
    }
    await new Promise(resolve=>setTimeout(resolve,1200))
  }
  const gasPrice = BigInt(await rpc('eth_gasPrice'))
  const gasLimit = 150000n
  assert(BigInt(await rpc('eth_getBalance',from,'latest')) >= value+gasPrice*gasLimit)
  assert(BigInt(await rpc('eth_estimateGas',{from,to:a.address,value:toQuantity(value)})) <= gasLimit)
  const tx = Transaction.from({type:0,chainId:78756,nonce:0,to:a.address,value,gasLimit,gasPrice})
  tx.signature = key.sign(tx.unsignedHash)
  await chain()
  const payload = tx.serialized
  await preflight()
  mark()
  const sent = await rpc('eth_sendRawTransaction',payload)
  assert(sent === tx.hash)
  return sent
}
export async function send(a, wallet, from, preflight, mark) {
  validate(a)
  const chainId = toQuantity(a.chainId)
  const call = (method,params=[])=>wallet.request({method,params})
  if (await call('eth_chainId') !== chainId) {
    try { await call('wallet_switchEthereumChain',[{chainId}]) }
    catch (err) {
      if (err.code !== 4902) throw err
      const symbol = 'USDSP'
      await call('wallet_addEthereumChain',[{chainId,chainName:'Stapleport Testnet',
        nativeCurrency:{name:'Stapleport USD',symbol,decimals:18},blockExplorerUrls:[explorer(a)],
        rpcUrls:[endpoint]}])
      await call('wallet_switchEthereumChain',[{chainId}])
    }
  }
  const value = parseUnits(a.amount)
  const tx = {from,to:a.address,value:toQuantity(value)}
  assert(getAddress((await call('eth_accounts'))[0]) === from)
  await preflight()
  assert(getAddress((await call('eth_accounts'))[0]) === from)
  assert(await call('eth_chainId') === chainId)
  mark()
  const hash = await call('eth_sendTransaction',[tx])
  assert(validHash(hash))
  return hash
}
